<?php
/**
 * P7.3 (paid half) on a real WordPress: five spam comments go, five legitimate ones stay, and undo works.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Engine\HistoryScanner;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpScanCandidateStore;
use AntiSpam\Platform\WordPress\Adapter\WpScanSession;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Pro\CleanupHandler;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\PhraseDetector;

/**
 * The promise this test keeps honest: a cleanup touches only what the scan flagged as `block`, the
 * actions are reversible, and running it twice does not act twice.
 *
 * A detector that blocks a known phrase stands in for the whole scoring stack: what is under test is
 * the applier and the state machine, not the detectors (those have their own suites).
 */
final class BulkCleanupTest extends WordPressTestCase {

	/**
	 * Schema, licence rows and a scan built from real comments.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();
		EntitlementRegistry::declareRows( PlanTable::rows() );
	}

	/**
	 * Only the `block` rows are acted on; the legitimate ones keep their status.
	 *
	 * @return void
	 */
	public function test_cleanup_spams_only_what_the_scan_flagged(): void {
		list( $spam, $legit ) = $this->history();
		$store                = $this->cleanup( 'spam' );

		self::assertSame( 5, $store['applied'], 'the five flagged comments were not all spammed' );

		foreach ( $spam as $id ) {
			self::assertSame( 'spam', $this->approved( $id ), 'a flagged comment survived' );
		}

		foreach ( $legit as $id ) {
			self::assertSame( '1', $this->approved( $id ), 'a legitimate comment was touched' );
		}
	}

	/**
	 * Trash is the undo buffer: `wp_untrash_comment` brings the row back exactly as it was.
	 *
	 * @return void
	 */
	public function test_trash_is_reversible(): void {
		list( $spam ) = $this->history();
		$this->cleanup( 'trash' );

		foreach ( $spam as $id ) {
			self::assertSame( 'trash', $this->approved( $id ), 'the comment did not reach the trash' );

			\wp_untrash_comment( $id );

			self::assertSame( '1', $this->approved( $id ), 'untrash did not restore the comment' );
		}
	}

	/**
	 * A second run over the same scan is a no-op: the candidates are already `applied`.
	 *
	 * @return void
	 */
	public function test_the_second_run_acts_on_nothing(): void {
		list( $spam ) = $this->history();
		$first        = $this->cleanup( 'trash' );
		$second       = $this->cleanup( 'trash' );

		self::assertSame( 5, $first['applied'] );
		self::assertSame( 0, $second['applied'], 'a double submit acted twice' );
		self::assertSame( 0, $second['pending'] );
	}

	/**
	 * A subscriber cannot reach the applier at all, and nothing is written.
	 *
	 * @return void
	 */
	public function test_the_handler_refuses_without_the_capability(): void {
		list( $spam ) = $this->history();
		$this->scan();
		$before = $this->statuses( $spam );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$handler = new CleanupHandler(
			new WpScanCandidateStore( new SystemClock() ),
			new \AntiSpam\Platform\WordPress\Adapter\WpRequestReader(),
			new \AntiSpam\Platform\WordPress\Adapter\WpTranslator( 'lean-antispam' ),
			Entitlement::of( Plan::Solo, LicenseStatus::Active, 1 )
		);

		$refused = false;

		try {
			$handler->handle();
		} catch ( \Exception $exception ) {
			$refused = 'WPDieException' === $exception::class;
		}

		self::assertTrue( $refused, 'a subscriber was not refused' );
		self::assertSame( $before, $this->statuses( $spam ), 'a refused request changed a comment' );
	}

	/**
	 * Seeds five flagged and five legitimate comments, then scans them.
	 *
	 * @return array{0:list<int>,1:list<int>}
	 */
	private function history(): array {
		$spam = array();

		for ( $index = 0; $index < 5; $index++ ) {
			$spam[] = $this->comment( 'buy cheap pills http://spam.example/' . $index, '1' );
		}

		$legit = array();

		for ( $index = 0; $index < 5; $index++ ) {
			$legit[] = $this->comment( 'thanks, the caching tip helped me a lot', '1' );
		}

		$this->scan();

		return array( $spam, $legit );
	}

	/**
	 * Scans the current history and returns the scan id.
	 *
	 * @return string
	 */
	private function scan(): string {
		$clock   = new SystemClock();
		$session = new WpScanSession(
			new \AntiSpam\Platform\WordPress\Adapter\WpHistorySource(),
			new HistoryScanner( Pipeline::withDetectors( array( new PhraseDetector( DetectorKey::fromString( 'test.flagged' ), 'spam.example' ) ) ) ),
			new WpScanCandidateStore( $clock ),
			$clock
		);

		$session->start( HistoryKind::Comment );

		while ( ! $session->next( $session->context(), 100 )->isLast() ) {
			continue;
		}

		return $session->state()['scan_id'];
	}

	/**
	 * Applies one mode to the current scan, the way the handler does, and reports what happened.
	 *
	 * @param string $mode Spam or trash.
	 * @return array{applied:int,pending:int}
	 */
	private function cleanup( string $mode ): array {
		$clock   = new SystemClock();
		$store   = new WpScanCandidateStore( $clock );
		$applier = new \AntiSpam\Platform\WordPress\Adapter\WpCommentApplier();
		$scanId  = $this->scanId();
		$applied = 0;

		foreach ( $store->pending( $scanId, 100 ) as $row ) {
			if ( $applier->apply( $row['object_id'], $mode ) ) {
				++$applied;
				$store->markApplied( $scanId, array( $row['object_id'] ), 0 );
			}
		}

		return array(
			'applied' => $applied,
			'pending' => \count( $store->pending( $scanId, 100 ) ),
		);
	}

	/**
	 * The scan id the last scan wrote into the option.
	 *
	 * @return string
	 */
	private function scanId(): string {
		$state = \get_option( WpScanSession::OPTION, array() );

		return \is_array( $state ) ? (string) ( $state['scan_id'] ?? '' ) : '';
	}

	/**
	 * One approved comment.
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

	/**
	 * Statuses of the given comments, as a comparable list.
	 *
	 * @param list<int> $ids Comment identifiers.
	 * @return list<string>
	 */
	private function statuses( array $ids ): array {
		$out = array();

		foreach ( $ids as $id ) {
			$out[] = $id . ':' . $this->approved( $id );
		}

		return $out;
	}
}
