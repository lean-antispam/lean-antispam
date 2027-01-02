<?php
/**
 * Global function shims for WordPress/WooCommerce calls that Brain Monkey does not provide.
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

use AntiSpam\Tests\Support\NoticeCollector;

if ( ! function_exists( 'wc_add_notice' ) ) {
	/**
	 * Records WooCommerce notices so guard tests can assert on them.
	 *
	 * @param string $message Message.
	 * @param string $type Notice type.
	 * @return void
	 */
	function wc_add_notice( string $message, string $type = 'success' ): void {
		NoticeCollector::add( $message, $type );
	}
}
