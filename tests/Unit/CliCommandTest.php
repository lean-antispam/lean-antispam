<?php
/**
 * `wp antispam`: what it prints, what it refuses, and what it never writes (ADR-099, P7.2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\DnsAnswer;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\HistoryScanner;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpScanCandidateStore;
use AntiSpam\Platform\WordPress\Adapter\WpScanSession;
use AntiSpam\Platform\WordPress\Cli\AntispamCommand;
use AntiSpam\Tests\Support\CliFailureException;
use AntiSpam\Tests\Support\EntitledLicenseProvider;
use AntiSpam\Tests\Support\FixedDecisionLogReader;
use AntiSpam\Tests\Support\FixedSiteFacts;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemoryHistorySource;
use AntiSpam\Tests\Support\InMemoryPolicyLists;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\MapDnsResolver;
use AntiSpam\Tests\Support\RecordingOutput;
use AntiSpam\Tests\Support\RecordingPolicyImporter;
use DateTimeImmutable;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The command is tested without WP-CLI on purpose: output, parsing and refusals are ordinary logic, and
 * the regressions that matter here are silent ones — a dry run that writes, a refusal that exits zero.
 *
 * It runs on `WordPressTestCase`, not a bare `TestCase`: the command reaches WordPress through the scan
 * session (`get_option`/`update_option`), and a test that depends on those functions existing because an
 * earlier test happened to define them passes locally and fails on a clean CI checkout. The stub has to
 * be part of this test, not of the suite's ordering.
 */
final class CliCommandTest extends WordPressTestCase {

	/**
	 * Temporary files created by a test.
	 *
	 * @var list<string>
	 */
	private array $temporary = array();

	/**
	 * The plan registry is static state shared across the suite.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		EntitlementRegistry::reset();
	}

	/**
	 * Leaves no scratch files and no declared plans behind.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( $this->temporary as $path ) {
			if ( \is_file( $path ) ) {
				\unlink( $path );
			}
		}

		$this->temporary = array();

		parent::tearDown();
	}

	/**
	 * `status` answers the questions an agency asks first.
	 *
	 * @return void
	 */
	public function test_status_reports_the_site_state(): void {
		list( $command, $output ) = $this->build();

		$command->status();

		$fields = $output->lastFields();

		self::assertSame( '1.2.0', $fields['plugin_version'] );
		self::assertSame( '5', $fields['schema_version'] );
		self::assertSame( '1', $fields['datasets_files'] );
		self::assertSame( 'enforce', $fields['mode'] );
		self::assertSame( 'free', $fields['plan'] );
		self::assertSame( 'fail_open', $fields['fail_mode'] );
		self::assertSame( 12, \strlen( $fields['datasets_version'] ) );
	}

	/**
	 * Observe mode is visible, because "why is nothing blocked?" must have an answer in one command.
	 *
	 * @return void
	 */
	public function test_status_shows_observe_when_dry_run_is_on(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DryRun, SettingValue::fromBool( true ) );

		list( $command, $output ) = $this->build( array( 'settings' => $settings ) );

		$command->status();

		self::assertSame( 'observe', $output->lastFields()['mode'] );
	}

	/**
	 * `log --action` filters, and `--limit` is clamped instead of trusted.
	 *
	 * @return void
	 */
	public function test_log_filters_by_action_and_clamps_the_limit(): void {
		$log = new FixedDecisionLogReader(
			array(
				array(
					'id'     => '3',
					'action' => 'block',
					'score'  => '80',
				),
				array(
					'id'     => '2',
					'action' => 'allow',
					'score'  => '10',
				),
			)
		);

		list( $command, $output ) = $this->build( array( 'log' => $log ) );

		$command->log(
			array(),
			array(
				'action' => 'block',
				'limit'  => '999999',
				'since'  => '7',
			)
		);

		self::assertSame( 1, \count( $output->lastRows() ) );
		self::assertSame( '3', $output->lastRows()[0]['id'] );
		self::assertSame( array( array( 7, 5000 ) ), $log->recentCalls );
	}

	/**
	 * A typo in `--action` is an error, not an empty table.
	 *
	 * @return void
	 */
	public function test_log_refuses_an_unknown_action(): void {
		list( $command ) = $this->build();

		$this->expectException( CliFailureException::class );
		$this->expectExceptionMessageMatches( '/Unknown --action/' );

		$command->log( array(), array( 'action' => 'spam' ) );
	}

	/**
	 * `explain` on a missing row fails loudly — a silent empty table would look like "nothing happened".
	 *
	 * @return void
	 */
	public function test_explain_requires_an_existing_row(): void {
		list( $command ) = $this->build();

		$this->expectException( CliFailureException::class );
		$this->expectExceptionMessageMatches( '/No decision with id 99/' );

		$command->explain( array( '99' ) );
	}

	/**
	 * The explanation carries the arithmetic: score, thresholds and the signed gap to each action.
	 *
	 * @return void
	 */
	public function test_explain_reports_distances_to_each_threshold(): void {
		$log = new FixedDecisionLogReader(
			array(),
			array(
				'7' => array(
					'id'           => '7',
					'created_at'   => '2026-12-10 10:00:00',
					'kind'         => 'comment',
					'action'       => 'review',
					'would_action' => '',
					'score'        => '62',
					'detectors'    => 'honeypot.field:85',
					'reasons'      => 'honeypot',
				),
			)
		);

		list( $command, $output ) = $this->build( array( 'log' => $log ) );

		$command->explain( array( '7' ) );

		$fields = $output->lastFields();

		self::assertSame( '62', $fields['score'] );
		self::assertSame( '-8', $fields['distance_to_block'] );
		self::assertSame( '12', $fields['distance_to_review'] );
		self::assertStringContainsString( 'block=70', $fields['thresholds'] );
		self::assertSame( 'honeypot.field:85', $fields['components'] );
	}

	/**
	 * `policy` is a paid operation and the refusal names the plan.
	 *
	 * @return void
	 */
	public function test_policy_is_gated_on_a_free_site(): void {
		list( $command ) = $this->build();

		$this->expectException( CliFailureException::class );
		$this->expectExceptionMessageMatches( '/Studio and Agency/' );

		$command->policy( array( 'export' ) );
	}

	/**
	 * `export` prints a schema-1 document on stdout by default.
	 *
	 * @return void
	 */
	public function test_policy_export_prints_json(): void {
		$this->grantPolicy();
		list( $command, $output ) = $this->build( array( 'entitlement' => $this->studio() ) );

		$command->policy( array( 'export' ) );

		self::assertStringContainsString( '"schema": 1', $output->lines[0] );
		self::assertStringContainsString( '"plugin": "lean-antispam"', $output->lines[0] );
	}

	/**
	 * Without `--yes` nothing is written, and the operator sees the diff instead.
	 *
	 * @return void
	 */
	public function test_import_refuses_without_yes(): void {
		$this->grantPolicy();
		list( $command, $output, , , $importer ) = $this->build( array( 'entitlement' => $this->studio() ) );
		$file                                    = $this->policyFile();

		try {
			$command->policy( array( 'import' ), array( 'file' => $file ) );
			self::fail( 'import must refuse without --yes' );
		} catch ( CliFailureException $exception ) {
			self::assertStringContainsString( 'without --yes', $exception->getMessage() );
		}

		self::assertSame( array(), $importer->documents );
		self::assertNotSame( array(), $output->lastRows(), 'the diff should have been printed' );
	}

	/**
	 * `--dry-run` prints and stops: no write, even with `--yes` in the same command.
	 *
	 * @return void
	 */
	public function test_dry_run_never_writes(): void {
		$this->grantPolicy();
		list( $command, $output, , , $importer ) = $this->build( array( 'entitlement' => $this->studio() ) );

		$command->policy(
			array( 'import' ),
			array(
				'file'    => $this->policyFile(),
				'dry-run' => true,
				'yes'     => true,
			)
		);

		self::assertSame( array(), $importer->documents );
		self::assertSame( array( 'Dry run: nothing was written.' ), $output->successes );
	}

	/**
	 * With `--yes` exactly one document reaches the importer.
	 *
	 * @return void
	 */
	public function test_import_applies_with_yes(): void {
		$this->grantPolicy();
		list( $command, $output, , , $importer ) = $this->build( array( 'entitlement' => $this->studio() ) );

		$command->policy(
			array( 'import' ),
			array(
				'file' => $this->policyFile(),
				'yes'  => true,
			)
		);

		self::assertCount( 1, $importer->documents );
		self::assertStringContainsString( 'Applied', $output->successes[0] );
	}

	/**
	 * A broken file is refused before anything else happens.
	 *
	 * @return void
	 */
	public function test_import_refuses_an_invalid_file(): void {
		$this->grantPolicy();
		list( $command, , , , $importer ) = $this->build( array( 'entitlement' => $this->studio() ) );

		$file = $this->temporaryFile( (string) \json_encode( array( 'schema' => 9 ) ) );

		try {
			$command->policy(
				array( 'import' ),
				array(
					'file' => $file,
					'yes'  => true,
				)
			);
			self::fail( 'an unsupported schema must be refused' );
		} catch ( CliFailureException $exception ) {
			self::assertStringContainsString( 'Invalid policy file', $exception->getMessage() );
		}

		self::assertSame( array(), $importer->documents );
	}

	/**
	 * `check` validates without applying; `diff` against the site's own export finds nothing.
	 *
	 * @return void
	 */
	public function test_check_and_diff_on_an_identical_document(): void {
		$this->grantPolicy();
		list( $command, $output ) = $this->build( array( 'entitlement' => $this->studio() ) );

		$command->policy( array( 'export' ), array( 'file' => $this->temporaryFile( '' ) ) );
		$export = (string) \file_get_contents( $this->temporary[0] );

		$command->policy( array( 'check' ), array( 'file' => $this->temporary[0] ) );

		$checked = $output->successes[ \count( $output->successes ) - 1 ] ?? '';
		self::assertStringContainsString( 'ok:', $checked );

		$identical = $this->temporaryFile( $export );
		$command->policy( array( 'diff' ), array( 'file' => $identical ) );
		self::assertContains( 'No differences.', $output->successes );
	}

	/**
	 * The early-layer numbers come from the same port the settings panel reads (P7.5 C2, ADR-109).
	 *
	 * @return void
	 */
	public function test_status_reports_the_early_layer_numbers(): void {
		$stats = new class() implements \AntiSpam\Platform\WordPress\Cli\EarlyStatsInterface {
			/**
			 * Counts nothing; the report is what the test reads.
			 *
			 * @param string      $bucket Bucket.
			 * @param string|null $marker Marker.
			 * @param int         $count Amount.
			 * @return void
			 */
			public function record( string $bucket, ?string $marker = null, int $count = 1 ): void {
				unset( $bucket, $marker, $count );
			}

			/**
			 * A fixed report.
			 *
			 * @param int $days Window.
			 * @return array{list:int,flood:int,tuning:int,would:int,bots:array<string,int>,bytes:int,sampled:bool}
			 */
			public function summary( int $days ): array {
				unset( $days );

				return array(
					'list'    => 2,
					'flood'   => 1,
					'tuning'  => 0,
					'would'   => 7,
					'bots'    => array( 'gptbot' => 3 ),
					'bytes'   => 3 * 51200,
					'sampled' => true,
				);
			}
		};

		list( $command, $output ) = $this->build( array( 'stats' => $stats ) );

		$command->status();

		$fields = $output->lastFields();

		self::assertSame( '3', $fields['early_blocked_30d'] );
		self::assertSame( '7', $fields['early_would_block_30d'] );
		self::assertSame( 'gptbot', $fields['early_bots_top'] );
		self::assertSame( '≈153600', $fields['early_bytes_saved'] );
		self::assertSame( 'sampled', $fields['early_stats_source'] );
	}

	/**
	 * The audit of an existing base is Solo-and-up; a free install is refused before a single row is read
	 * (P7.4, ADR-104).
	 *
	 * @return void
	 */
	public function test_email_audit_is_refused_on_the_free_plan(): void {
		$resolver = new MapDnsResolver( array(), DnsAnswer::missing() );

		list( $command ) = $this->build(
			array(
				'history' => $this->auditHistory(),
				'dns'     => $resolver,
			)
		);

		$this->expectException( CliFailureException::class );
		$this->expectExceptionMessageMatches( '/Solo, Studio and Agency/' );

		try {
			$command->email_audit();
		} finally {
			self::assertSame( array(), $resolver->asked, 'a refused audit must not resolve anything' );
		}
	}

	/**
	 * A paying plan gets numbers, and the command says out loud that nothing was changed.
	 *
	 * @return void
	 */
	public function test_email_audit_reports_counts_and_writes_nothing(): void {
		EntitlementRegistry::declareRows( array( 'solo' => array( Feature::EmailAudit ) ) );

		list( $command, $output ) = $this->build(
			array(
				'entitlement' => Entitlement::of( Plan::Solo, LicenseStatus::Active ),
				'history'     => $this->auditHistory(),
				'dns'         => new MapDnsResolver(
					array(
						'acme-plumbing.com' => DnsAnswer::deliverable(),
						'ghost-mail.com'    => DnsAnswer::missing(),
					)
				),
			)
		);

		$command->email_audit( array(), array( 'kind' => 'user' ) );

		$fields = array();

		foreach ( $output->tables[0]['rows'] as $row ) {
			$fields[ (string) $row['field'] ] = (string) $row['value'];
		}

		self::assertSame( 'user', $fields['kind'] );
		self::assertSame( '3', $fields['rows_checked'] );
		self::assertSame( '2', $fields['deliverable'] );
		self::assertSame( '1', $fields['missing'] );
		self::assertSame( 'ghost-mail.com=1', $fields['missing_domains'] );
		self::assertSame( '', $fields['next_after'] );
		self::assertStringContainsString( 'Nothing was changed', $output->successes[0] );
		self::assertSame( 'ghost-mail.com', $output->tables[1]['rows'][0]['domain'] );
	}

	/**
	 * An unknown `--kind` names the values it accepts instead of guessing.
	 *
	 * @return void
	 */
	public function test_email_audit_rejects_an_unknown_kind(): void {
		EntitlementRegistry::declareRows( array( 'solo' => array( Feature::EmailAudit ) ) );

		list( $command ) = $this->build(
			array(
				'entitlement' => Entitlement::of( Plan::Solo, LicenseStatus::Active ),
				'history'     => $this->auditHistory(),
				'dns'         => new MapDnsResolver( array(), DnsAnswer::deliverable() ),
			)
		);

		$this->expectException( CliFailureException::class );
		$this->expectExceptionMessageMatches( '/Unknown --kind "bogus"/' );

		$command->email_audit( array(), array( 'kind' => 'bogus' ) );
	}

	/**
	 * Three users: two on a working domain, one on a dead one.
	 *
	 * @return InMemoryHistorySource
	 */
	private function auditHistory(): InMemoryHistorySource {
		return new InMemoryHistorySource(
			array(
				HistoryKind::User->value => array(
					$this->userRow( 21, 'olena@acme-plumbing.com' ),
					$this->userRow( 22, 'petro@acme-plumbing.com' ),
					$this->userRow( 23, 'spam@ghost-mail.com' ),
				),
			)
		);
	}

	/**
	 * One existing user row with an address.
	 *
	 * @param int    $id Row id.
	 * @param string $email Address.
	 * @return Submission
	 */
	private function userRow( int $id, string $email ): Submission {
		return new Submission(
			SubmissionId::fromString( (string) $id ),
			SubmissionKind::Registration,
			null,
			EmailAddress::fromString( $email ),
			UserAgent::fromString( null ),
			Content::fromString( 'existing user ' . $id ),
			array( 'history' => HistoryKind::User->value ),
			new DateTimeImmutable( '2025-01-01 00:00:00' )
		);
	}

	/**
	 * Builds the command with recording collaborators.
	 *
	 * @param array<string,mixed> $overrides Optional settings/log/entitlement.
	 * @return array{0:AntispamCommand,1:RecordingOutput,2:InMemorySettingsRepository,3:InMemoryPolicyLists,4:RecordingPolicyImporter,5:FixedDecisionLogReader}
	 */
	private function build( array $overrides = array() ): array {
		$output   = new RecordingOutput();
		$settings = $overrides['settings'] ?? new InMemorySettingsRepository();
		$lists    = new InMemoryPolicyLists();
		$log      = $overrides['log'] ?? new FixedDecisionLogReader();
		$importer = new RecordingPolicyImporter();
		$licence  = new EntitledLicenseProvider( $overrides['entitlement'] ?? null );
		$history  = $overrides['history'] ?? null;
		$dns      = $overrides['dns'] ?? null;
		$stats    = $overrides['stats'] ?? null;

		$command = new AntispamCommand(
			$settings,
			$log,
			new FixedSiteFacts(),
			$lists,
			$importer,
			$licence,
			new FrozenClock( '2026-12-10T12:00:00+00:00' ),
			$output,
			$overrides['session'] ?? null,
			$history,
			$dns,
			$stats
		);

		return array( $command, $output, $settings, $lists, $importer, $log );
	}

	/**
	 * `scan` reads pre-existing history and reports it, with no plan gate (P7.3).
	 *
	 * @return void
	 */
	public function test_scan_reports_history_rows(): void {
		$clock   = new FrozenClock( '2026-12-10T12:00:00+00:00' );
		$session = new WpScanSession(
			new InMemoryHistorySource(
				array(
					HistoryKind::Comment->value => array(
						$this->submission( 11 ),
						$this->submission( 12 ),
					),
				)
			),
			new HistoryScanner( Pipeline::withDetectors( array() ) ),
			new WpScanCandidateStore( $clock ),
			$clock
		);

		list( $command, $output ) = $this->build( array( 'session' => $session ) );

		$command->scan();

		$rows = $output->lastRows();

		self::assertCount( 2, $rows, 'one row per scanned comment' );
		self::assertSame( '11', $rows[0]['object'] );
		self::assertSame( 'comment', $rows[0]['kind'] );
		self::assertSame( 'allow', $rows[0]['action'], 'no detectors means no score, and that is a plain allow' );
		self::assertStringContainsString( 'Scanned 2 row(s)', $output->successes[0] );
	}

	/**
	 * A host without history refuses instead of printing an empty table.
	 *
	 * @return void
	 */
	public function test_scan_refuses_without_a_history_source(): void {
		list( $command ) = $this->build();

		$this->expectException( CliFailureException::class );

		$command->scan();
	}

	/**
	 * One comment-shaped submission for the scan tests.
	 *
	 * @param int $id Identifier.
	 * @return Submission
	 */
	private function submission( int $id ): Submission {
		return new Submission(
			SubmissionId::fromString( (string) $id ),
			SubmissionKind::Comment,
			null,
			null,
			UserAgent::fromString( null ),
			Content::fromString( 'existing comment ' . $id ),
			array( 'history' => HistoryKind::Comment->value ),
			new DateTimeImmutable( '2025-01-01 00:00:00' )
		);
	}

	/**
	 * Bulk cleanup is Solo-and-up: a free install is refused before anything is read (P7.3, ADR-101).
	 *
	 * @return void
	 */
	public function test_cleanup_is_refused_on_the_free_plan(): void {
		$session = $this->session();
		$session->start( HistoryKind::Comment );

		list( $command ) = $this->build( array( 'session' => $session ) );

		$this->expectException( CliFailureException::class );
		$this->expectExceptionMessage( 'Solo' );

		$command->cleanup(
			array(),
			array(
				'apply' => 'spam',
				'yes'   => true,
			)
		);
	}

	/**
	 * A real run needs `--yes`; without it the command says so and changes nothing.
	 *
	 * @return void
	 */
	public function test_cleanup_requires_yes_before_writing(): void {
		$session = $this->session();
		$session->start( HistoryKind::Comment );
		$this->grantCleanup();

		list( $command ) = $this->build(
			array(
				'session'     => $session,
				'entitlement' => Entitlement::of( Plan::Solo, LicenseStatus::Active, 1 ),
			)
		);

		$this->expectException( CliFailureException::class );
		$this->expectExceptionMessage( 'without --yes' );

		$command->cleanup(
			array(),
			array(
				'apply' => 'spam',
				'scan'  => '20261210-testscan',
			)
		);
	}

	/**
	 * Permanent deletion needs a second flag on top of `--yes`: one flag is not enough for an
	 * irreversible act.
	 *
	 * @return void
	 */
	public function test_cleanup_delete_requires_force(): void {
		$session = $this->session();
		$session->start( HistoryKind::Comment );
		$this->grantCleanup();

		list( $command ) = $this->build(
			array(
				'session'     => $session,
				'entitlement' => Entitlement::of( Plan::Solo, LicenseStatus::Active, 1 ),
			)
		);

		$this->expectException( CliFailureException::class );
		$this->expectExceptionMessage( '--force' );

		$command->cleanup(
			array(),
			array(
				'apply' => 'delete',
				'yes'   => true,
				'scan'  => '20261210-testscan',
			)
		);
	}

	/**
	 * With the plan, `--yes` and an empty candidate list the run is a no-op that says so.
	 *
	 * @return void
	 */
	public function test_cleanup_reports_a_zero_batch_honestly(): void {
		$session = $this->session();
		$session->start( HistoryKind::Comment );
		$this->grantCleanup();

		list( $command, $output ) = $this->build(
			array(
				'session'     => $session,
				'entitlement' => Entitlement::of( Plan::Solo, LicenseStatus::Active, 1 ),
			)
		);

		$command->cleanup(
			array(),
			array(
				'apply' => 'trash',
				'yes'   => true,
				'scan'  => '20261210-testscan',
			)
		);

		self::assertStringContainsString( 'Applied trash to 0 row(s)', $output->successes[0] );
	}

	/**
	 * Declares the Solo row that sells bulk cleanup — a gate with no row refuses everything.
	 *
	 * @return void
	 */
	private function grantCleanup(): void {
		EntitlementRegistry::declareRows( array( 'solo' => array( Feature::BulkCleanup ) ) );
	}

	/**
	 * A session over an empty in-memory history — enough for the gate tests, which never reach a row.
	 *
	 * @return WpScanSession
	 */
	private function session(): WpScanSession {
		$clock = new FrozenClock( '2026-12-10T12:00:00+00:00' );

		return new WpScanSession(
			new InMemoryHistorySource( array() ),
			new HistoryScanner( Pipeline::withDetectors( array() ) ),
			new WpScanCandidateStore( $clock ),
			$clock
		);
	}

	/**
	 * Declares the Studio row that sells policy export/import.
	 *
	 * @return void
	 */
	private function grantPolicy(): void {
		EntitlementRegistry::declareRows( array( 'studio' => array( Feature::PolicyExportImport ) ) );
	}

	/**
	 * A Studio entitlement.
	 *
	 * @return Entitlement
	 */
	private function studio(): Entitlement {
		return Entitlement::of( Plan::Studio, LicenseStatus::Active, 10 );
	}

	/**
	 * A policy file with one changed threshold.
	 *
	 * @return string Path.
	 */
	private function policyFile(): string {
		return $this->temporaryFile(
			(string) \json_encode(
				array(
					'schema'   => 1,
					'plugin'   => 'lean-antispam',
					'settings' => array( 'threshold_block' => 65 ),
				)
			)
		);
	}

	/**
	 * Writes a scratch file outside the repository.
	 *
	 * @param string $contents Contents.
	 * @return string Path.
	 */
	private function temporaryFile( string $contents ): string {
		$path = (string) \tempnam( \sys_get_temp_dir(), 'antispam-policy-' );

		\file_put_contents( $path, $contents );

		$this->temporary[] = $path;

		return $path;
	}
}
