<?php
/**
 * Tests for the migration runner (docs/PLAN.md S4, TESTING.md T6).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\MigrationInterface;
use AntiSpam\Platform\WordPress\Adapter\WpEventDispatcher;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\RecordingMigration;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Actions;
use InvalidArgumentException;

/**
 * Version bookkeeping, idempotency and reversibility — the three things a failed upgrade needs.
 */
final class MigrationRunnerTest extends WordPressTestCase {

	/**
	 * Installs a fake database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();
	}

	/**
	 * Pending migrations run in order and the version advances.
	 *
	 * @return void
	 */
	public function test_migrate_runs_pending_migrations(): void {
		$first  = new RecordingMigration( 1 );
		$second = new RecordingMigration( 2 );
		$runner = $this->runner( array( $second, $first ) );

		Actions\expectDone( 'antispam_schema_migrated' )->twice();

		self::assertSame( 2, $runner->migrate() );
		self::assertSame( array( 'up:1' ), $first->calls );
		self::assertSame( array( 'up:2' ), $second->calls );
		self::assertSame( 2, $runner->currentVersion() );
		self::assertSame( 2, $runner->latestVersion() );
	}

	/**
	 * Running again applies nothing (idempotent).
	 *
	 * @return void
	 */
	public function test_migrate_is_idempotent(): void {
		$migration = new RecordingMigration( 1 );
		$runner    = $this->runner( array( $migration ) );

		$runner->migrate();

		self::assertSame( 0, $runner->migrate() );
		self::assertSame( array( 'up:1' ), $migration->calls );
	}

	/**
	 * Rollback reverts in reverse order and lowers the version.
	 *
	 * @return void
	 */
	public function test_rollback_reverts_in_reverse_order(): void {
		$first  = new RecordingMigration( 1 );
		$second = new RecordingMigration( 2 );
		$runner = $this->runner( array( $first, $second ) );

		$runner->migrate();

		self::assertSame( 2, $runner->rollback( 0 ) );
		self::assertSame( array( 'up:2', 'down:2' ), $second->calls );
		self::assertSame( array( 'up:1', 'down:1' ), $first->calls );
		self::assertSame( 0, $runner->currentVersion() );
	}

	/**
	 * A downgrade of one version reverts exactly the newest migration (TESTING.md T15.5).
	 *
	 * @return void
	 */
	public function test_rollback_one_version_keeps_older_schema(): void {
		$first        = new RecordingMigration( 1 );
		$second       = new RecordingMigration( 2 );
		$third        = new RecordingMigration( 3 );
		$runner_three = $this->runner( array( $first, $second, $third ) );

		$runner_three->migrate();

		Actions\expectDone( 'antispam_schema_reverted' )->once();

		self::assertSame( 1, $runner_three->rollback( 2 ) );
		self::assertSame( array( 'up:3', 'down:3' ), $third->calls );
		self::assertSame( array( 'up:2' ), $second->calls );
		self::assertSame( array( 'up:1' ), $first->calls );
		self::assertSame( 2, $runner_three->currentVersion() );

		// Migrating forward again re-applies only the reverted migration.
		$third->calls = array();
		self::assertSame( 1, $runner_three->migrate() );
		self::assertSame( array( 'up:3' ), $third->calls );
	}

	/**
	 * Duplicate versions are rejected at construction.
	 *
	 * @return void
	 */
	public function test_duplicate_versions_are_rejected(): void {
		$threw = false;

		try {
			$this->runner( array( new RecordingMigration( 1 ), new RecordingMigration( 1 ) ) );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * Table names use the site prefix.
	 *
	 * @return void
	 */
	public function test_table_name_uses_prefix(): void {
		self::assertSame( 'wp_antispam_decisions', MigrationRunner::table( 'decisions' ) );
	}

	/**
	 * Default migration set is ordered and named.
	 *
	 * @return void
	 */
	public function test_default_migrations(): void {
		$versions = \array_map(
			static fn ( MigrationInterface $migration ): int => $migration->version(),
			MigrationRunner::defaultMigrations()
		);

		self::assertSame( array( 1, 2, 3, 4, 5, 6 ), $versions, 'the paid lists table is the add-on\'s migration (ADR-085); 4 adds the body fingerprint (ADR-094); 5 adds the per-detector breakdown and the dry-run intent (ADR-098); 6 adds the scan candidates table (P7.3)' );
	}

	/**
	 * Runner over the given migrations.
	 *
	 * @param list<MigrationInterface> $migrations Migrations.
	 * @return MigrationRunner
	 */
	private function runner( array $migrations ): MigrationRunner {
		return new MigrationRunner( $migrations, new WpSettingsRepository(), new WpEventDispatcher() );
	}
}
