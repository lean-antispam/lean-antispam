<?php
/**
 * T6.6–T6.8: the same plugin on a network — per-site tables, no data leaking between sites, and an
 * uninstall that reaches every site.
 *
 * This suite only runs under `bin/wp-tests-env.sh --run --multisite` (WP_MULTISITE=1): the test
 * library installs a network for it, and `is_multisite()` is the honest skip condition.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Cron;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;

/**
 * Multisite behaviour of the persistence layer.
 */
final class MultisiteTest extends WordPressTestCase {

	/**
	 * Requires a network: a single-site run cannot answer any question this file asks.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		if ( ! \is_multisite() ) {
			self::markTestSkipped( 'Multisite only: run `bin/wp-tests-env.sh --run --multisite`.' );
		}

		$this->reset_all_sites();
	}

	/**
	 * Tables live per site and DDL is not transactional, so every site has to be cleaned.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		parent::tear_down();

		$this->reset_all_sites();
	}

	/**
	 * Drops the plugin's data on every site of the network.
	 *
	 * @return void
	 */
	private function reset_all_sites(): void {
		if ( ! \is_multisite() || ! \function_exists( 'get_sites' ) ) {
			return;
		}

		foreach ( \get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			\switch_to_blog( $site_id );
			$this->reset_plugin_state();
			\restore_current_blog();
		}
	}

	/**
	 * Table name on a specific site of the network.
	 *
	 * @param int    $site_id Site id.
	 * @param string $suffix  Table suffix ("decisions" / "suppressions").
	 * @return string
	 */
	private function site_table( int $site_id, string $suffix ): string {
		global $wpdb;

		return $wpdb->get_blog_prefix( $site_id ) . 'antispam_' . $suffix;
	}

	/**
	 * A new site gets its own tables on the first request after it is created (T6.6).
	 *
	 * Network activation runs the activation hook once, on one site. Every other site is upgraded
	 * lazily by `Installer::maybeUpgrade()` on `plugins_loaded` — that lazy path is what this test
	 * measures, because a site created tomorrow must not be left without tables.
	 *
	 * @return void
	 */
	public function test_a_new_site_gets_its_own_tables_on_the_first_request(): void {
		Installer::activate();

		$main_tables = array(
			$this->site_table( 1, 'decisions' ),
			$this->site_table( 1, 'suppressions' ),
		);

		$site_id = self::factory()->blog->create();

		self::assertGreaterThan( 1, $site_id, 'the factory did not create a second site' );

		\switch_to_blog( $site_id );

		try {
			// Fresh site: no tables yet, no version option.
			self::assertFalse( \get_option( MigrationRunner::VERSION_OPTION, false ), 'a fresh site already had a schema version' );

			Installer::maybeUpgrade();

			self::assertTrue( $this->table_exists( $this->site_table( $site_id, 'decisions' ) ), 'the new site got no decisions table' );
			self::assertTrue( $this->table_exists( $this->site_table( $site_id, 'suppressions' ) ), 'the new site got no suppressions table' );
			self::assertNotSame(
				$this->site_table( 1, 'decisions' ),
				$this->site_table( $site_id, 'decisions' ),
				'both sites would share one table, which is exactly what per-site prefixes prevent'
			);
		} finally {
			\restore_current_blog();
		}

		foreach ( $main_tables as $table ) {
			self::assertTrue( $this->table_exists( $table ), "the main site lost {$table} when another site was upgraded" );
		}
	}

	/**
	 * Rows written on one site stay on that site's table (T6.7).
	 *
	 * @return void
	 */
	public function test_decisions_do_not_leak_between_sites(): void {
		global $wpdb;

		$site_id = self::factory()->blog->create();

		\switch_to_blog( $site_id );
		Installer::maybeUpgrade();
		$site_table = $this->site_table( $site_id, 'decisions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name.
		$wpdb->query( "INSERT INTO {$site_table} (created_at, kind, action, score, reasons, subject_hash) VALUES (NOW(), 'comment', 'spam', 90, 'site-b', '')" );
		self::assertSame( 1, $this->row_count( $site_table ) );
		\restore_current_blog();

		Installer::activate();
		$main_table = $this->site_table( 1, 'decisions' );

		self::assertSame( 0, $this->row_count( $main_table ), 'a row written on another site is visible on the main site' );
		self::assertSame( 1, $this->row_count( $site_table ), 'the row written on the other site disappeared' );
	}

	/**
	 * Uninstall walks the network: every site loses its tables, options and cron events (T6.8, T14).
	 *
	 * @return void
	 */
	public function test_uninstall_removes_data_on_every_site(): void {
		$site_id = self::factory()->blog->create();

		\switch_to_blog( $site_id );
		Installer::maybeUpgrade();
		\update_option( 'antispam_rl_0123456789abcdef', 3, false );
		\restore_current_blog();

		Installer::activate();

		Installer::uninstall();

		foreach ( \get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $id ) {
			\switch_to_blog( $id );

			try {
				self::assertFalse( $this->table_exists( $this->site_table( $id, 'decisions' ) ), "site {$id} kept its decisions table" );
				self::assertFalse( $this->table_exists( $this->site_table( $id, 'suppressions' ) ), "site {$id} kept its suppressions table" );
				self::assertFalse( \get_option( Installer::VERSION_OPTION, false ), "site {$id} kept the plugin version option" );
				self::assertFalse( \get_option( MigrationRunner::VERSION_OPTION, false ), "site {$id} kept the schema version option" );
				self::assertFalse( \wp_next_scheduled( Installer::CRON_HOOK ), "site {$id} kept the dataset cron event" );
				self::assertFalse( \wp_next_scheduled( Cron::HOOK_PURGE ), "site {$id} kept the retention cron event" );
				self::assertSame( 0, WpRateLimiter::purge(), "site {$id} still had rate-limit counters" );
			} finally {
				\restore_current_blog();
			}
		}
	}
}
