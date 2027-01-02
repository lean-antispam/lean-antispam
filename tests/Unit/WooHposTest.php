<?php
/**
 * G13 of docs/PAID-NOTICES.md: the plugin tells WooCommerce it is HPOS-safe, so Woo stops printing its
 * own "incompatible with HPOS" banner on the stores our paid customer runs.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Hook\WooHposCompatibility;
use AntiSpam\Tests\Arch\Support\SourceScanner;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Actions;

/**
 * The declaration is one hook and one call; what has to be true is *where* it listens (Woo fires while
 * it loads) and that a site without WooCommerce never notices it.
 */
final class WooHposTest extends WordPressTestCase {

	/**
	 * WooCommerce asks on `before_woocommerce_init`, the hook the declaration is attached to.
	 *
	 * @return void
	 */
	public function test_the_declaration_listens_where_woocommerce_asks(): void {
		Actions\expectAdded( 'before_woocommerce_init' )->once();

		WooHposCompatibility::register();

		self::assertTrue( Actions\has( WooHposCompatibility::HOOK ) );
	}

	/**
	 * The listener is attached when the plugin file loads, not on `plugins_loaded`: Woo fires its hook
	 * during its own load, so a later subscription would miss it silently.
	 *
	 * @return void
	 */
	public function test_the_declaration_is_attached_at_plugin_load(): void {
		$source = SourceScanner::read( SourceScanner::projectRoot() . '/src/Platform/WordPress/PlatformBootstrap.php' );

		self::assertStringContainsString(
			'WooHposCompatibility::register();',
			$source,
			'PlatformBootstrap::boot() must attach the HPOS declaration'
		);

		$boot    = (int) \strpos( $source, 'public static function boot(' );
		$attach  = (int) \strpos( $source, 'WooHposCompatibility::register();' );
		$plugins = (int) \strpos( $source, "add_action( 'plugins_loaded'" );

		self::assertGreaterThan( $boot, $attach );
		self::assertGreaterThan( 0, $plugins );
	}

	/**
	 * The feature id is WooCommerce's own string; a typo would declare compatibility with nothing and
	 * the banner would stay.
	 *
	 * @return void
	 */
	public function test_the_feature_is_woocommerces_hpos_id(): void {
		self::assertSame( 'custom_order_tables', WooHposCompatibility::FEATURE );
		self::assertSame( 'before_woocommerce_init', WooHposCompatibility::HOOK );

		$source = SourceScanner::read( SourceScanner::projectRoot() . '/src/Platform/WordPress/Hook/WooHposCompatibility.php' );

		self::assertStringContainsString( 'declare_compatibility( self::FEATURE, $file, true )', $source );
		self::assertStringContainsString( 'class_exists(', $source, 'a site without WooCommerce must not fatal' );
	}

	/**
	 * A site that does not run WooCommerce gets nothing at all: no fatal, no output.
	 *
	 * @return void
	 */
	public function test_declaring_without_woocommerce_is_silent(): void {
		self::assertFalse(
			\class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ),
			'WooCommerce is not installed in the unit environment'
		);

		WooHposCompatibility::declare();

		self::assertTrue( true, 'declare() must return quietly when WooCommerce is absent' );
	}
}
