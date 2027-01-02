<?php
/**
 * T6.1–T6.4: `dbDelta()` on a real MySQL — the part of the migration story no fake can prove.
 *
 * The unit suite asserts the SQL string the migration builds. This file asserts what the server does
 * with it: the two tables appear, every index exists, the version option is written once, a second
 * run is a no-op, `rollback()` drops only what it names, and uninstalling leaves no trace.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;

/**
 * Migrations against the real database.
 */
final class MigrationsTest extends WordPressTestCase {

	/**
	 * Builds a runner over the plugin's own migration list.
	 *
	 * @return MigrationRunner
	 */
	private function runner(): MigrationRunner {
		return new MigrationRunner( MigrationRunner::defaultMigrations(), new WpSettingsRepository() );
	}

	/**
	 * Activation creates both tables with the indexes the queries rely on (T6.1).
	 *
	 * @return void
	 */
	public function test_activation_creates_both_tables_with_their_indexes(): void {
		Installer::activate();

		$decisions    = MigrationRunner::table( 'decisions' );
		$suppressions = MigrationRunner::table( 'suppressions' );

		self::assertTrue( $this->table_exists( $decisions ), 'activation did not create the decisions table' );
		self::assertTrue( $this->table_exists( $suppressions ), 'activation did not create the suppressions table' );

		// `content_hash` is migration 4 (ADR-094): the campaign detector counts rows by fingerprint on
		// every submission, so without this index that read becomes a table scan.
		self::assertSame(
			array( 'PRIMARY', 'action_created', 'content_hash', 'created_at', 'subject_hash' ),
			$this->index_names( $decisions )
		);
		self::assertSame(
			array( 'PRIMARY', 'expires_at', 'subject_unique' ),
			$this->index_names( $suppressions )
		);

		// `detectors` and `would_action` are migration 5 (ADR-098): the log has to answer "made of
		// what" and "what would dry run have done" without re-deriving either from today's settings.
		self::assertSame(
			array( 'id', 'created_at', 'kind', 'action', 'score', 'reasons', 'subject_hash', 'subject_kind', 'content_hash', 'detectors', 'would_action' ),
			$this->column_names( $decisions )
		);
		self::assertSame(
			array( 'id', 'subject_hash', 'subject_kind', 'reason', 'created_at', 'expires_at' ),
			$this->column_names( $suppressions )
		);
	}

	/**
	 * The version option records the latest migration, not the number of runs (T6.2).
	 *
	 * @return void
	 */
	public function test_activation_stamps_the_latest_schema_version(): void {
		Installer::activate();

		self::assertSame(
			(string) $this->runner()->latestVersion(),
			(string) \get_option( MigrationRunner::VERSION_OPTION )
		);
		self::assertSame(
			$this->runner()->latestVersion(),
			$this->runner()->currentVersion()
		);
	}

	/**
	 * A second activation (or an upgrade boot) applies nothing and keeps the data (T6.3).
	 *
	 * @return void
	 */
	public function test_migrating_twice_is_a_no_op(): void {
		global $wpdb;

		Installer::activate();

		$decisions = MigrationRunner::table( 'decisions' );
		$columns   = $this->column_names( $decisions );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name.
		$wpdb->query( "INSERT INTO {$decisions} (created_at, kind, action, score, reasons, subject_hash) VALUES (NOW(), 'comment', 'spam', 90, 'test', '')" );

		self::assertSame( 0, $this->runner()->migrate(), 'a second migrate() re-applied migrations' );
		self::assertSame( 1, $this->row_count( $decisions ), 'the second run lost the stored rows' );
		self::assertSame( $columns, $this->column_names( $decisions ), 'the schema drifted on a no-op run' );
	}

	/**
	 * A rollback drops only the tables of the migrations it reverts, and migrate() rebuilds them (T6.4).
	 *
	 * @return void
	 */
	public function test_rollback_drops_only_the_newer_table_and_migrate_restores_it(): void {
		Installer::activate();

		$decisions    = MigrationRunner::table( 'decisions' );
		$suppressions = MigrationRunner::table( 'suppressions' );

		// The free plugin owns six migrations (3 adds `subject_kind`, 4 the body fingerprint, 5 the
		// per-detector breakdown and the dry-run intent, 6 the scan candidates of ADR-100); the lists
		// table moved to the add-on with its own version option (ADR-085), so rolling back to 1 reverts
		// 6, 5, 4, 3 and 2 — five migrations, and the candidates table goes with the sixth.
		$candidates = MigrationRunner::table( 'scan_candidates' );

		self::assertSame( 5, $this->runner()->rollback( 1 ), 'rollback(1) should revert every migration above version 1' );
		self::assertFalse( $this->table_exists( $candidates ), 'rollback(1) left the scan candidates behind' );
		self::assertFalse( $this->table_exists( $suppressions ), 'rollback(1) left the newer table behind' );
		self::assertTrue( $this->table_exists( $decisions ), 'rollback(1) dropped a table it was not asked to' );
		self::assertNotContains( 'subject_kind', $this->column_names( $decisions ), 'migration 3 was not reverted' );
		self::assertNotContains( 'would_action', $this->column_names( $decisions ), 'migration 5 was not reverted' );
		self::assertSame( '1', (string) \get_option( MigrationRunner::VERSION_OPTION ) );

		self::assertSame( 5, $this->runner()->migrate(), 'migrate() did not re-apply the reverted migrations' );
		self::assertTrue( $this->table_exists( $suppressions ), 're-migrating did not recreate the table' );
		self::assertSame(
			array( 'PRIMARY', 'expires_at', 'subject_unique' ),
			$this->index_names( $suppressions ),
			'the recreated table lost its indexes'
		);
		self::assertContains( 'subject_kind', $this->column_names( $decisions ), 'the column did not come back' );
	}

	/**
	 * Uninstall leaves nothing: no tables, no options, no cron events, no rate-limit rows (T6.5, T14).
	 *
	 * This is the promise the privacy section of readme.txt makes, measured on a real database rather
	 * than on a mocked one.
	 *
	 * @return void
	 */
	public function test_uninstall_leaves_no_trace_of_the_plugin(): void {
		global $wpdb;

		Installer::activate();

		$decisions = MigrationRunner::table( 'decisions' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name.
		$wpdb->query( "INSERT INTO {$decisions} (created_at, kind, action, score, reasons, subject_hash) VALUES (NOW(), 'comment', 'spam', 90, 'test', '')" );

		\update_option( 'antispam_rl_0123456789abcdef', 7, false );

		self::assertNotFalse( \wp_next_scheduled( Installer::CRON_HOOK ), 'activation scheduled no cron event' );

		Installer::uninstallSite();

		foreach ( Installer::ownedTables() as $table ) {
			self::assertFalse( $this->table_exists( $table ), "uninstall left the {$table} table behind" );
		}

		// The list above is only as complete as ownedTables(): assert the table side of migration 6
		// directly, so a future migration that forgets the uninstall list turns this red.
		self::assertFalse( $this->table_exists( MigrationRunner::table( 'scan_candidates' ) ), 'uninstall left the scan candidates table behind' );

		foreach ( Installer::ownedOptions() as $option ) {
			self::assertFalse( \get_option( $option, false ), "uninstall left the {$option} option behind" );
		}

		self::assertFalse( \wp_next_scheduled( Installer::CRON_HOOK ) );
		self::assertFalse( \wp_next_scheduled( \AntiSpam\Platform\WordPress\Cron::HOOK_PURGE ) );

		$leftovers = $wpdb->get_col(
			$wpdb->prepare( 'SELECT option_name FROM %i WHERE option_name LIKE %s', $wpdb->options, 'antispam_rl_%' )
		);
		self::assertSame( array(), $leftovers, 'uninstall left rate-limit counters behind' );
	}
}
