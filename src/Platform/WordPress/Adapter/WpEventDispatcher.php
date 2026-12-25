<?php
/**
 * Telemetry to WordPress actions (and the debug log only when debugging is on).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\EventDispatcherInterface;

/**
 * Payloads are scalars and PII-free by contract, so firing a WP action is safe for other plugins.
 */
final class WpEventDispatcher implements EventDispatcherInterface {

	/**
	 * Fires an action other plugins (and our own debug logging) can observe.
	 *
	 * @param string                    $event Event name.
	 * @param array<string,scalar|null> $payload Non-PII payload.
	 * @return void
	 */
	public function dispatch( string $event, array $payload = array() ): void {
		\do_action( 'antispam_' . \str_replace( '.', '_', $event ), $payload );
	}
}
