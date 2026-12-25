<?php
/**
 * Tests for the WordPress bootstrap and lifecycle wiring (docs/TESTING.md T2, T6).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\PlatformBootstrap;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;

/**
 * Nothing is registered at file load; `boot()` only schedules lifecycle hooks.
 */
final class PlatformBootstrapTest extends WordPressTestCase {

	/**
	 * The test double needs the plugin constants the bootstrap reads.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! \defined( 'ANTISPAM_VERSION' ) ) {
			\define( 'ANTISPAM_VERSION', '0.0.1' );
		}

		if ( ! \defined( 'ANTISPAM_FILE' ) ) {
			\define( 'ANTISPAM_FILE', __DIR__ . '/../../lean-antispam.php' );
		}

		if ( ! \defined( 'ANTISPAM_DIR' ) ) {
			\define( 'ANTISPAM_DIR', \dirname( __DIR__, 2 ) );
		}

		// Already at the current version: no upgrade path (and therefore no migrations) is exercised here.
		$this->options()->set( Installer::VERSION_OPTION, Installer::installedVersion() );
		Functions\when( 'dbDelta' )->justReturn( array() );
	}

	/**
	 * `boot()` registers lifecycle hooks and defers everything else to `plugins_loaded`.
	 *
	 * @return void
	 */
	public function test_boot_defers_runtime_hooks(): void {
		Functions\expect( 'register_activation_hook' )->once()->with( ANTISPAM_FILE, array( Installer::class, 'activate' ) );
		Functions\expect( 'register_deactivation_hook' )->once()->with( ANTISPAM_FILE, array( Installer::class, 'deactivate' ) );
		Actions\expectAdded( 'plugins_loaded' )->once();
		Actions\expectAdded( Installer::CRON_HOOK )->once();

		PlatformBootstrap::boot();

		self::assertTrue( true );
	}

	/**
	 * `register()` attaches the settings screen hooks and does not load translations by hand.
	 *
	 * @return void
	 */
	public function test_register_attaches_admin_hooks(): void {
		// WordPress loads plugin translations itself (WP.org + JIT loader); the legacy call is gone.
		Functions\expect( 'load_plugin_textdomain' )->never();

		$added = array();
		Actions\expectAdded( 'admin_init' )->once()->whenHappen(
			static function ( $callback ) use ( &$added ): void {
				$added[] = \is_array( $callback ) ? 'admin_init' : 'unexpected';
			}
		);
		Actions\expectAdded( 'admin_menu' )->atLeast()->once();
		// `admin_post_antispam_export` and `admin_post_antispam_suppress` are absent on purpose: both
		// routes are the add-on's, and a catalog build must not register a route it cannot serve
		// (ADR-086, ADR-087).

		PlatformBootstrap::register();

		self::assertContains( 'admin_init', $added );
	}

	/**
	 * Cron callback reports dataset health without throwing.
	 *
	 * @return void
	 */
	public function test_refresh_datasets_dispatches_health_event(): void {
		Actions\expectDone( 'antispam_datasets_refreshed' )->once()->with( \Mockery::type( 'array' ) );

		PlatformBootstrap::refreshDatasets();

		self::assertTrue( true );
	}

	/**
	 * Manifest path points inside the plugin directory.
	 *
	 * @return void
	 */
	public function test_manifest_path_is_inside_plugin(): void {
		self::assertStringEndsWith( '/datasets/manifest.json', PlatformBootstrap::manifestPath() );
	}
}
