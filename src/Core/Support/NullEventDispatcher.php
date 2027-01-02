<?php
/**
 * Event dispatcher that drops every event.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\EventDispatcherInterface;

/**
 * Default wiring before an adapter attaches a real sink.
 */
final class NullEventDispatcher implements EventDispatcherInterface {

	/**
	 * Drops the event.
	 *
	 * @param string                    $event Event name.
	 * @param array<string,scalar|null> $payload Non-PII payload.
	 * @return void
	 */
	public function dispatch( string $event, array $payload = array() ): void {
		unset( $event, $payload );
	}
}
