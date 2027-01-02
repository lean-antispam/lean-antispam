<?php
/**
 * Base class for T6: a real WordPress, a real MySQL, and a plugin state that does not leak.
 *
 * Why this exists: the unit suite runs against fakes, so it can prove which SQL string was built but
 * never that MySQL accepts it. Everything here talks to the server the same way production does.
 *
 * Note on DDL: `WP_UnitTestCase` normally rewrites `CREATE TABLE` / `DROP TABLE` into their TEMPORARY
 * forms so a test cannot leave a schema behind. That rewrite is removed here — the migrations and the
 * uninstaller are exactly the DDL under test, and a `DROP TEMPORARY TABLE` aimed at a real table is a
 * silent no-op that would make `rollback()` and `uninstall()` look broken when they are not.
 * Isolation comes from {@see self::reset_plugin_state()} running before *and* after each test.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Cron;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Tests\Support\AddonPresence;
use WP_UnitTestCase;

/**
 * Plugin-state helpers shared by the integration tests.
 */
abstract class WordPressTestCase extends WP_UnitTestCase {

	/**
	 * Starts every test from a site where the plugin has never been installed.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		// ADR-116: the paid add-on lives in its own repository; a suite that needs it — or the tariff
		// table it declares — skips instead of failing when this checkout has no `pro/`.
		AddonPresence::skipIfMissing( $this );
		AddonPresence::skipWithoutPlanRows( $this );

		// DDL is the subject here: let it reach MySQL as written (see the class docblock).
		\remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		\remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		$this->reset_plugin_state();
	}

	/**
	 * Cleans up after the transaction is rolled back, because option and row cleanup inside it would
	 * be undone by that rollback while the schema change would not.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		parent::tear_down();

		$this->reset_plugin_state();
	}

	/**
	 * Drops the plugin's tables and forgets its options, cron events and rate-limit counters.
	 *
	 * @return void
	 */
	protected function reset_plugin_state(): void {
		global $wpdb;

		foreach ( Installer::ownedTables() as $table ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- plugin-owned table name from ownedTables().
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $table );
		}

		foreach ( Installer::ownedOptions() as $option ) {
			\delete_option( $option );
		}

		// The add-on keeps its own schema version and its own table (ADR-085). Dropping a table is
		// DDL (committed immediately) while deleting the option is DML (rolled back at tear_down), so
		// leaving the option behind here makes the next activation see "already migrated" on a table
		// that no longer exists.
		if ( \class_exists( \AntiSpam\Pro\Boot::class ) ) {
			\delete_option( \AntiSpam\Pro\Boot::SCHEMA_OPTION );
		}

		$lists = isset( $wpdb->prefix ) && \is_string( $wpdb->prefix ) ? $wpdb->prefix . 'antispam_lists' : '';

		if ( '' !== $lists ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- plugin-owned table name built from $wpdb->prefix; identifiers cannot be prepare()d.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $lists );
		}

		WpRateLimiter::purge();
		\wp_clear_scheduled_hook( Installer::CRON_HOOK );
		\wp_clear_scheduled_hook( Cron::HOOK_PURGE );
	}

	/**
	 * Whether the table exists in the current schema.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	protected function table_exists( string $table ): bool {
		global $wpdb;

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return $found === $table;
	}

	/**
	 * Index names of a table, including the primary key.
	 *
	 * @param string $table Full table name.
	 * @return list<string>
	 */
	protected function index_names( string $table ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A );
		$rows = \is_array( $rows ) ? $rows : array();

		$names = array();

		foreach ( $rows as $row ) {
			$name = $row['Key_name'] ?? '';

			if ( \is_string( $name ) && '' !== $name && ! \in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}

		\sort( $names );

		return $names;
	}

	/**
	 * Column names of a table, in table order.
	 *
	 * @param string $table Full table name.
	 * @return list<string>
	 */
	protected function column_names( string $table ): array {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ), ARRAY_A );
		$rows = \is_array( $rows ) ? $rows : array();

		$names = array();

		foreach ( $rows as $row ) {
			$name = $row['Field'] ?? '';

			if ( \is_string( $name ) && '' !== $name ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * Row count of a plugin table, read as a plain integer.
	 *
	 * @param string $table Full table name.
	 * @return int
	 */
	protected function row_count( string $table ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) );
	}
}
