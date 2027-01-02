<?php
/**
 * Test double: collects WooCommerce notices raised by guards.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

/**
 * A typed collector keeps `$GLOBALS` out of assertions, so static analysis stays useful.
 */
final class NoticeCollector {

	/**
	 * Collected notices: [message, type].
	 *
	 * @var list<array{0:string,1:string}>
	 */
	public static array $notices = array();

	/**
	 * Records a notice.
	 *
	 * @param string $message Message.
	 * @param string $type Type.
	 * @return void
	 */
	public static function add( string $message, string $type = 'success' ): void {
		self::$notices[] = array( $message, $type );
	}

	/**
	 * Clears the collector.
	 *
	 * @return void
	 */
	public static function reset(): void {
		self::$notices = array();
	}
}
