<?php
/**
 * Port: structured, PII-free telemetry (docs/ARCHITECTURE.md §8).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

/**
 * Payloads are scalars only: no IPs, no emails, no message bodies.
 */
interface EventDispatcherInterface {

	/**
	 * Emits an event.
	 *
	 * @param string                    $event Dotted event name, e.g. "decision.made".
	 * @param array<string,scalar|null> $payload Non-PII payload.
	 * @return void
	 */
	public function dispatch( string $event, array $payload = array() ): void;
}
