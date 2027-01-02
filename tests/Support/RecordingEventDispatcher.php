<?php
/**
 * Test double: event dispatcher that records every event.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\EventDispatcherInterface;

/**
 * Lets tests assert on telemetry without a logging stack.
 */
final class RecordingEventDispatcher implements EventDispatcherInterface {

	/**
	 * Recorded events: [name, payload].
	 *
	 * @var list<array{0:string,1:array<string,scalar|null>}>
	 */
	public array $events = array();

	/**
	 * Records an event.
	 *
	 * @param string                    $event Event name.
	 * @param array<string,scalar|null> $payload Payload.
	 * @return void
	 */
	public function dispatch( string $event, array $payload = array() ): void {
		$this->events[] = array( $event, $payload );
	}

	/**
	 * Event names in order.
	 *
	 * @return list<string>
	 */
	public function names(): array {
		return \array_map(
			static fn ( array $event ): string => $event[0],
			$this->events
		);
	}
}
