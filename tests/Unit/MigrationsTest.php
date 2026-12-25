<?php
/**
 * Tests for the schema migrations (docs/PLAN.md S4, TESTING.md T6).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Adapter\WpEventDispatcher;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Migration\Migration001DecisionsTable;
use AntiSpam\Platform\WordPress\Migration\Migration002SuppressionsTable;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * `dbDelta` is stubbed, but the SQL it receives is ours — so the schema is asserted here.
 */
final class MigrationsTest extends WordPressTestCase {

	/**
	 * Captured dbDelta calls.
	 *
	 * @var list<string>
	 */
	private array $schema = array();

	/**
	 * Installs the fake database and a dbDelta stub.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->schema = array();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();

		if ( ! \defined( 'ABSPATH' ) ) {
			\define( 'ABSPATH', \dirname( __DIR__, 2 ) . '/' );
		}

		Functions\when( 'dbDelta' )->alias(
			function ( string $sql ): void {
				$this->schema[] = $sql;
			}
		);
	}

	/**
	 * The decisions table carries the columns and indexes reports need.
	 *
	 * @return void
	 */
	public function test_decisions_table_schema(): void {
		$migration = new Migration001DecisionsTable();

		self::assertSame( 1, $migration->version() );

		$migration->up();

		self::assertCount( 1, $this->schema );

		$sql = $this->schema[0];

		self::assertStringContainsString( 'CREATE TABLE wp_antispam_decisions', $sql );
		self::assertStringContainsString( 'created_at datetime NOT NULL', $sql );
		self::assertStringContainsString( 'action varchar(16) NOT NULL', $sql );
		self::assertStringContainsString( 'subject_hash char(64)', $sql );
		self::assertStringContainsString( 'KEY action_created (action, created_at)', $sql );
		self::assertStringContainsString( 'PRIMARY KEY  (id)', $sql );
	}

	/**
	 * The suppressions table enforces one row per subject.
	 *
	 * @return void
	 */
	public function test_suppressions_table_schema(): void {
		$migration = new Migration002SuppressionsTable();

		self::assertSame( 2, $migration->version() );

		$migration->up();

		$sql = $this->schema[0];

		self::assertStringContainsString( 'CREATE TABLE wp_antispam_suppressions', $sql );
		self::assertStringContainsString( 'UNIQUE KEY subject_unique (subject_hash, subject_kind)', $sql );
		self::assertStringContainsString( 'expires_at datetime NULL DEFAULT NULL', $sql );
	}

	/**
	 * Downgrading one version drops only the newest table and stays migratable (T15.5).
	 *
	 * @return void
	 */
	public function test_downgrade_drops_only_the_newest_table(): void {
		$runner = new MigrationRunner(
			MigrationRunner::defaultMigrations(),
			new WpSettingsRepository(),
			new WpEventDispatcher()
		);

		self::assertSame( 6, $runner->migrate(), 'every default migration runs once' );

		$GLOBALS['wpdb']->queries = array();

		self::assertSame( 5, $runner->rollback( 1 ), 'rollback(1) reverts everything above version 1' );
		self::assertSame( 1, $runner->currentVersion() );

		$dropped = \implode( "\n", $GLOBALS['wpdb']->queries );

		self::assertStringContainsString( 'DROP TABLE IF EXISTS wp_antispam_suppressions', $dropped );
		self::assertStringContainsString( 'DROP TABLE IF EXISTS wp_antispam_scan_candidates', $dropped );
		self::assertStringNotContainsString( 'DROP TABLE IF EXISTS wp_antispam_decisions', $dropped );

		// The site is still a working 1.0 install: the decisions table survived, and the upgrade re-applies.
		$this->schema = array();

		self::assertSame( 5, $runner->migrate(), 'the reverted migrations run again' );
		self::assertCount( 2, $this->schema, 'migrations 2 and 6 create tables; 3–5 alter columns, and the paid lists table is the add-on\'s (ADR-085)' );
		self::assertStringContainsString( 'CREATE TABLE wp_antispam_suppressions', \implode( "\n", $this->schema ) );
		self::assertStringContainsString( 'CREATE TABLE wp_antispam_scan_candidates', \implode( "\n", $this->schema ) );
		self::assertSame( 6, $runner->currentVersion() );
	}

	/**
	 * Both migrations are reversible: the rollback path drops what they created.
	 *
	 * @return void
	 */
	public function test_migrations_are_reversible(): void {
		( new Migration001DecisionsTable() )->down();
		( new Migration002SuppressionsTable() )->down();

		$sql = \implode( "\n", $GLOBALS['wpdb']->queries );

		self::assertStringContainsString( 'DROP TABLE IF EXISTS wp_antispam_decisions', $sql );
		self::assertStringContainsString( 'DROP TABLE IF EXISTS wp_antispam_suppressions', $sql );
	}
}
