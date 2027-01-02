<?php
/**
 * Tells WooCommerce the plugin is safe with High-Performance Order Storage (docs/PAID-NOTICES.md G13).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

/**
 * Neither half of the product touches `wp_postmeta` for orders: the checkout guard validates posted
 * fields, the add-on scores the order through the HPOS-aware CRUD API (ADR-080). WooCommerce cannot
 * see that from the outside, so without this declaration it prints its own "incompatible with HPOS"
 * banner on every HPOS store — the one place a paying customer reads something untrue about us.
 *
 * WooCommerce fires `before_woocommerce_init` while it loads, so the listener is attached at plugin
 * load (`PlatformBootstrap::boot()`), not on `plugins_loaded`.
 */
final class WooHposCompatibility {

	/**
	 * Action WooCommerce fires for compatibility declarations.
	 */
	public const HOOK = 'before_woocommerce_init';

	/**
	 * Feature id of High-Performance Order Storage.
	 */
	public const FEATURE = 'custom_order_tables';

	/**
	 * Attaches the declaration.
	 *
	 * @return void
	 */
	public static function register(): void {
		\add_action( self::HOOK, array( self::class, 'declare' ), 10, 0 );
	}

	/**
	 * Declares compatibility, or does nothing when WooCommerce is not installed.
	 *
	 * @return void
	 */
	public static function declare(): void {
		if ( ! \class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			return;
		}

		$file = \defined( 'ANTISPAM_FILE' ) ? \constant( 'ANTISPAM_FILE' ) : '';

		if ( '' === $file ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( self::FEATURE, $file, true );
	}
}
