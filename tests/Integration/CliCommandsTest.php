<?php
/**
 * `wp antispam` on a real WordPress: real tables, real comments, real options (GAP-2 follow-up).
 *
 * The unit suite proves what the command prints against fakes; this file proves the same commands
 * against the adapters production uses — the scan cursor in `wp_options`, candidates in the plugin
 * tables, the decision log as `WpDecisionLog` wrote it — because those are the seams a fake hides.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Engine\HistoryScanner;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpHistorySource;
use AntiSpam\Platform\WordPress\Adapter\WpScanCandidateStore;
use AntiSpam\Platform\WordPress\Adapter\WpScanSession;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Cli\AntispamCommand;
use AntiSpam\Platform\WordPress\Cli\WpPolicyImporter;
use AntiSpam\Platform\WordPress\Cli\WpPolicyLists;
use AntiSpam\Platform\WordPress\Cli\WpSiteFacts;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\CliFailureException;
use AntiSpam\Tests\Support\EntitledLicenseProvider;
use AntiSpam\Tests\Support\FixedDnsResolver;
use AntiSpam\Tests\Support\PhraseDetector;
use AntiSpam\Tests\Support\RecordingOutput;

/**
 * The command, its real adapters and the tables they touch.
 */
final class CliCommandsTest extends WordPressTestCase {

	/**
	 * Scratch files written by a test.
	 *
	 * @var list<string>
	 */
	private array $temporary = array();

	/**
	 * Schema and plugin options, as an activated site has them.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();
	}

	/**
	 * Removes the scratch files.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->temporary as $path ) {
			if ( \is_file( $path ) ) {
				\unlink( $path );
			}
		}

		$this->temporary = array();

		parent::tear_down();
	}

	/**
	 * `scan --all` reads real comments and `cleanup --yes --apply=trash` trashes exactly the flagged ones.
	 *
	 * @return void
	 */
	public function test_scan_and_cleanup_act_on_real_comments(): void {
		$flagged = array( $this->comment( 'buy cheap pills http://spam.example/1', '1' ), $this->comment( 'more at http://spam.example/2', '1' ) );
		$legit   = $this->comment( 'thanks, that worked', '1' );

		list( $command, $output ) = $this->command();

		$command->scan( array(), array( 'all' => true ) );

		self::assertStringContainsString( '2 look like spam', \implode( "\n", $output->successes ), 'the real scan did not flag the seeded rows' );

		$command->cleanup(
			array(),
			array(
				'apply' => 'trash',
				'yes'   => true,
			)
		);

		self::assertStringContainsString( 'Applied trash to 2 row(s), 0 failed.', \implode( "\n", $output->successes ) );
		self::assertSame( 'trash', $this->approved( $flagged[0] ) );
		self::assertSame( 'trash', $this->approved( $flagged[1] ) );
		self::assertSame( '1', $this->approved( $legit ), 'cleanup touched a comment the scan did not flag' );

		// A second pass over the same scan has nothing left to apply.
		$again  = new RecordingOutput();
		$second = $this->command( output: $again )[0];
		$second->cleanup(
			array(),
			array(
				'apply' => 'trash',
				'yes'   => true,
			)
		);

		self::assertStringContainsString( 'Applied trash to 0 row(s), 0 failed.', \implode( "\n", $again->successes ) );
	}

	/**
	 * Without `--yes` the command stops before the first write, whatever the plan.
	 *
	 * @return void
	 */
	public function test_cleanup_refuses_to_write_without_yes(): void {
		$id = $this->comment( 'buy cheap pills http://spam.example/1', '1' );

		list( $command ) = $this->command();
		$command->scan( array(), array( 'all' => true ) );

		$refused = false;

		try {
			$command->cleanup( array(), array( 'apply' => 'trash' ) );
		} catch ( CliFailureException $exception ) {
			$refused = \str_contains( $exception->getMessage(), '--yes' );
		}

		self::assertTrue( $refused, 'cleanup wrote without --yes' );
		self::assertSame( '1', $this->approved( $id ), 'a refused cleanup changed a comment' );
	}

	/**
	 * A Free site is refused, and told which plans sell the command.
	 *
	 * @return void
	 */
	public function test_cleanup_is_gated_by_the_plan(): void {
		$this->comment( 'buy cheap pills http://spam.example/1', '1' );

		list( $command ) = $this->command( Entitlement::of( Plan::Free, LicenseStatus::Missing ) );
		$command->scan( array(), array( 'all' => true ) );

		$refused = false;

		try {
			$command->cleanup(
				array(),
				array(
					'apply' => 'trash',
					'yes'   => true,
				)
			);
		} catch ( CliFailureException $exception ) {
			$refused = \str_contains( $exception->getMessage(), 'Solo' );
		}

		self::assertTrue( $refused, 'a Free site ran the paid cleanup' );
	}

	/**
	 * `log` and `explain` read the row `WpDecisionLog` really wrote.
	 *
	 * @return void
	 */
	public function test_the_log_and_explain_read_a_real_row(): void {
		global $wpdb;

		$log = new WpDecisionLog( new SystemClock(), \wp_salt( 'antispam' ) );
		$log->record( Decision::of( Action::Block, Score::zero()->add( new Detection( DetectorKey::fromString( 'test.flagged' ), 90, Reason::RateLimited, array() ) ) ), 'comment', Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) ) );

		$id = (int) $wpdb->insert_id;

		self::assertGreaterThan( 0, $id, 'the decision row was not written' );

		list( $command, $output ) = $this->command();

		$command->log( array(), array() );

		self::assertNotEmpty( $output->tables, 'log printed no rows' );

		$rows = $output->tables[0]['rows'];
		self::assertSame( (string) $id, (string) ( $rows[0]['id'] ?? '' ), 'log did not read the row the adapter wrote' );

		$explained = new RecordingOutput();
		$this->command( output: $explained )[0]->explain( array( (string) $id ), array() );

		$fields = \array_column( $explained->tables[0]['rows'] ?? array(), 'value', 'field' );
		self::assertSame( 'block', (string) ( $fields['action'] ?? '' ) );
	}

	/**
	 * `policy export` writes a document `policy check` accepts again.
	 *
	 * @return void
	 */
	public function test_policy_export_round_trips_through_a_real_file(): void {
		$path              = \sys_get_temp_dir() . '/antispam-policy-' . \wp_generate_password( 8, false ) . '.json';
		$this->temporary[] = $path;

		list( $command, $output ) = $this->command();

		$command->policy( array( 'export' ), array( 'file' => $path ) );

		self::assertStringContainsString( 'Wrote ' . $path, \implode( "\n", $output->successes ) );
		self::assertFileExists( $path );

		$raw = \file_get_contents( $path );
		self::assertIsString( $raw );
		self::assertNotSame( '', $raw, 'the exported policy was empty' );

		$checked = new RecordingOutput();
		$this->command( output: $checked )[0]->policy( array( 'check' ), array( 'file' => $path ) );

		self::assertStringContainsString( 'ok:', \implode( "\n", $checked->successes ), 'the plugin rejected its own export' );
	}

	/**
	 * Builds the command on the adapters production wires up.
	 *
	 * @param Entitlement|null     $entitlement Plan in force; Agency by default.
	 * @param RecordingOutput|null $output Output collector; a new one when null.
	 * @return array{0:AntispamCommand,1:RecordingOutput}
	 */
	private function command( ?Entitlement $entitlement = null, ?RecordingOutput $output = null ): array {
		$clock   = new SystemClock();
		$values  = new WpSettingsRepository();
		$lists   = new WpPolicyLists();
		$output  = $output ?? new RecordingOutput();
		$session = new WpScanSession(
			new WpHistorySource(),
			new HistoryScanner( Pipeline::withDetectors( array( new PhraseDetector( DetectorKey::fromString( 'test.flagged' ), 'spam.example' ) ) ) ),
			new WpScanCandidateStore( $clock ),
			$clock
		);

		$command = new AntispamCommand(
			$values,
			new WpDecisionLog( $clock, \wp_salt( 'antispam' ) ),
			new WpSiteFacts(),
			$lists,
			new WpPolicyImporter( $values, $lists ),
			new EntitledLicenseProvider( $entitlement ?? Entitlement::of( Plan::Agency, LicenseStatus::Active, 1 ) ),
			$clock,
			$output,
			$session,
			new WpHistorySource(),
			new FixedDnsResolver(),
			null
		);

		return array( $command, $output );
	}

	/**
	 * One approved comment on a fresh post.
	 *
	 * @param string $content Body.
	 * @param string $approved Approval flag.
	 * @return int
	 */
	private function comment( string $content, string $approved ): int {
		$post = self::factory()->post->create();

		$id = \wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => $content,
				'comment_approved'     => $approved,
				'comment_author'       => 'Author',
				'comment_author_email' => 'author-' . \wp_generate_password( 6, false ) . '@example.com',
				'comment_author_IP'    => '203.0.113.10',
				'comment_date_gmt'     => \gmdate( 'Y-m-d H:i:s' ),
			)
		);

		return \is_int( $id ) ? $id : 0;
	}

	/**
	 * Approval flag of one comment, or `missing` when the row is gone.
	 *
	 * @param int $id Comment identifier.
	 * @return string
	 */
	private function approved( int $id ): string {
		$comment = \get_comment( $id );

		return $comment instanceof \WP_Comment ? $comment->comment_approved : 'missing';
	}
}
