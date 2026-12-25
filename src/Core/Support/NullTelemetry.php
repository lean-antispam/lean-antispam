<?php
/**
 * Telemetry implementation for platforms that collect nothing.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\TelemetryInterface;
use AntiSpam\Core\Domain\TelemetryEvent;

/**
 * Always off: the safe default for a new platform adapter, so a host cannot start counting by
 * accident just because the port exists.
 */
final class NullTelemetry implements TelemetryInterface {

	/**
	 * Never opted in.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool {
		return false;
	}

	/**
	 * Drops the event.
	 *
	 * @param TelemetryEvent $event Event to record.
	 * @return void
	 */
	public function record( TelemetryEvent $event ): void {
		unset( $event );
	}
}
