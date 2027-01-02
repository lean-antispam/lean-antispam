<?php
/**
 * Tests for activation/deactivation/upgrade bookkeeping (docs/TESTING.md T6).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * A plugin that leaves state behind on activation is a plugin that breaks on rollback.
 */
final class InstallerTest extends WordPressTestCase {

	/**
	 * Activation also runs migrations, so `dbDelta()` must exist (stubbed: schema is unit-tested separately).
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'dbDelta' )->justReturn( array() );
	}

	/**
	 * Activation stamps the version and schedules one cron event.
	 *
	 * @return void
	 */
	public function test_activate_schedules_cron_and_stamps_version(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), 'daily', Installer::CRON_HOOK );

		Installer::activate();

		self::assertSame( Installer::installedVersion(), $this->options()->get( Installer::VERSION_OPTION ) );
	}

	/**
	 * Activation never double-schedules.
	 *
	 * @return void
	 */
	public function test_activate_is_idempotent(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( \time() + 60 );
		Functions\expect( 'wp_schedule_event' )->never();

		Installer::activate();

		self::assertTrue( true );
	}

	/**
	 * Deactivation clears the cron hook and keeps data.
	 *
	 * @return void
	 */
	public function test_deactivate_clears_cron(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )->once()->with( Installer::CRON_HOOK );

		Installer::deactivate();

		self::assertSame( array(), $this->options()->all() );
	}

	/**
	 * Same version: no upgrade actions. Different version: before/after actions fire once.
	 *
	 * @return void
	 */
	public function test_maybe_upgrade_runs_only_on_version_change(): void {
		$this->options()->set( Installer::VERSION_OPTION, Installer::installedVersion() );
		$this->options()->set( MigrationRunner::VERSION_OPTION, Installer::latestSchemaVersion() );

		Actions\expectDone( 'antispam_before_upgrade' )->never();
		Installer::maybeUpgrade();

		$this->options()->set( Installer::VERSION_OPTION, '0.0.0' );

		Actions\expectDone( 'antispam_before_upgrade' )->once()->with( '0.0.0' );
		Actions\expectDone( 'antispam_upgraded' )->once()->with( '0.0.0', Installer::installedVersion() );
		Installer::maybeUpgrade();

		self::assertSame( Installer::installedVersion(), $this->options()->get( Installer::VERSION_OPTION ) );
	}

	/**
	 * A migration without a plugin version bump still runs — the bug that shipped a missing column.
	 *
	 * @return void
	 */
	public function test_a_schema_bump_upgrades_even_when_the_version_is_unchanged(): void {
		$this->options()->set( Installer::VERSION_OPTION, Installer::installedVersion() );
		$this->options()->set( MigrationRunner::VERSION_OPTION, Installer::latestSchemaVersion() - 1 );

		Actions\expectDone( 'antispam_before_upgrade' )->once();

		Installer::maybeUpgrade();

		self::assertSame( Installer::installedVersion(), $this->options()->get( Installer::VERSION_OPTION ) );
	}

	/**
	 * Uninstall knows every option it must delete.
	 *
	 * @return void
	 */
	public function test_owned_options_are_declared(): void {
		self::assertSame(
			array( 'antispam_settings', 'antispam_version', 'antispam_installed_at', 'antispam_upgrade_notice', 'antispam_schema_version', 'antispam_telemetry', 'antispam_dataset_stamp', 'antispam_plan_seen', 'antispam_plan_lost', 'antispam_license_key', 'antispam_trial_started', 'antispam_license_expiry_email', 'antispam_license_expiry_notice', 'antispam_license_notice', 'antispam_license_state_notice', 'antispam_license_mail_failed', 'antispam_license_lapsed_at', 'antispam_license_was_entitled', 'antispam_early_daily', 'antispam_restore_snapshot' ),
			Installer::ownedOptions()
		);
	}

	/**
	 * Uninstall drops both tables, every option and both cron hooks (T8.13, T14).
	 *
	 * @return void
	 */
	public function test_uninstall_site_drops_tables_and_options(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();

		$deleted = array();

		Functions\when( 'delete_option' )->alias(
			static function ( string $option ) use ( &$deleted ): bool {
				$deleted[] = $option;

				return true;
			}
		);
		Functions\expect( 'wp_clear_scheduled_hook' )->twice();

		Installer::uninstallSite();

		self::assertSame( Installer::ownedOptions(), $deleted );

		$sql = \implode( "\n", $GLOBALS['wpdb']->queries );

		self::assertStringContainsString( 'DROP TABLE IF EXISTS wp_antispam_decisions', $sql );
		self::assertStringContainsString( 'DROP TABLE IF EXISTS wp_antispam_suppressions', $sql );
		self::assertStringContainsString( 'DROP TABLE IF EXISTS wp_antispam_scan_candidates', $sql, 'the scan candidates table (migration 6) is owned by the free plugin too' );
	}

	/**
	 * A network uninstall visits every site: per-site tables live under different prefixes.
	 *
	 * @return void
	 */
	public function test_uninstall_visits_every_site_in_a_network(): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();

		$switched = array();

		Functions\when( 'is_multisite' )->justReturn( true );
		Functions\when( 'get_sites' )->justReturn( array( 1, 2 ) );
		Functions\when( 'switch_to_blog' )->alias(
			static function ( int $site_id ) use ( &$switched ): void {
				$switched[] = $site_id;
			}
		);
		Functions\when( 'restore_current_blog' )->justReturn( true );
		Functions\when( 'delete_option' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( true );

		Installer::uninstall();

		self::assertSame( array( 1, 2 ), $switched );
		// Three DROP TABLE statements (decisions, suppressions, scan_candidates) plus the rate-limit
		// counter sweep, per site: the lists table belongs to the add-on, which drops it in its own
		// uninstall.php (ADR-085).
		self::assertSame( 8, \count( $GLOBALS['wpdb']->queries ) );
	}
}
