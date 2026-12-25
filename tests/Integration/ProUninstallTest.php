<?php
/**
 * Uninstall on a real WordPress (ADR-085): the add-on drops only what it created.
 *
 * The two halves are separate plugins with separate `uninstall.php` files, so the promise is
 * two-sided: deleting the add-on keeps the free site's log, and deleting the free plugin keeps the
 * paying customer's allow/deny lists and the licence rows.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Pro\Boot;
use AntiSpam\Pro\Uninstall;
use AntiSpam\Pro\WpCustomListStore;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\AddonPresence;

/**
 * What survives an uninstall, and what must not.
 */
final class ProUninstallTest extends WordPressTestCase {

	/**
	 * Real schema for both plugins, and a list row nobody else would write.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		AddonPresence::skipIfMissing( $this );

		Installer::activate();
		Boot::activate();

		self::assertTrue( $this->store()->add( 'deny', 'email', '*@pro-uninstall-' . \wp_generate_password( 6, false ) . '.example' ), 'the add-on table did not accept a row' );
	}

	/**
	 * Drops the add-on table this suite creates, which the free reset does not own.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- plugin-owned table name.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $wpdb->prefix . 'antispam_lists' );
		\delete_option( Boot::SCHEMA_OPTION );

		parent::tear_down();
	}

	/**
	 * Deleting the add-on removes its table and schema option and leaves the free log alone.
	 *
	 * @return void
	 */
	public function test_uninstall_removes_the_addon_table_and_keeps_the_free_log(): void {
		global $wpdb;

		$lists    = $wpdb->prefix . 'antispam_lists';
		$decision = \AntiSpam\Platform\WordPress\Migration\MigrationRunner::table( 'decisions' );

		self::assertTrue( $this->table_exists( $lists ), 'precondition: the add-on table is missing' );
		self::assertTrue( $this->table_exists( $decision ), 'precondition: the free decisions table is missing' );

		Uninstall::run();

		self::assertFalse( $this->table_exists( $lists ), 'the add-on table survived uninstall' );
		self::assertFalse( \get_option( Boot::SCHEMA_OPTION, false ), 'the add-on schema option survived uninstall' );
		self::assertTrue( $this->table_exists( $decision ), 'the add-on uninstall dropped the free plugin table' );
		self::assertNotFalse( \get_option( WpSettingsRepository::OPTION, false ), 'the add-on uninstall dropped the free settings option' );
	}

	/**
	 * Deleting the free plugin clears the licence rows but keeps the lists a paying site typed.
	 *
	 * The lists belong to the add-on, which drops them in its own `uninstall.php`; a free plugin that
	 * deleted them on its own uninstall would destroy data it never created (ADR-085).
	 *
	 * @return void
	 */
	public function test_free_uninstall_clears_the_licence_rows_and_keeps_the_paid_lists(): void {
		global $wpdb;

		\update_option( LicenseOptions::KEY, 'LA1.' . \str_repeat( 'a', 24 ) . '.' . \str_repeat( 'b', 64 ), false );
		\update_option( LicenseOptions::TRIAL_STARTED, '1700000000', false );

		$lists = $wpdb->prefix . 'antispam_lists';

		Installer::uninstallSite();

		self::assertSame( '', (string) \get_option( LicenseOptions::KEY, '' ), 'the licence key outlived the free plugin' );
		self::assertSame( '', (string) \get_option( LicenseOptions::TRIAL_STARTED, '' ), 'the trial row outlived the free plugin' );
		self::assertTrue( $this->table_exists( $lists ), 'the free uninstall dropped the add-on table' );
		self::assertGreaterThan( 0, $this->store()->count(), 'the free uninstall emptied the add-on lists' );
	}

	/**
	 * The add-on store on the real table.
	 *
	 * @return WpCustomListStore
	 */
	private function store(): WpCustomListStore {
		return new WpCustomListStore( new SystemClock() );
	}
}
