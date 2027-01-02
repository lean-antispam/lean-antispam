<?php
/**
 * Usage counters for a standalone host: off, and it stays off until the host implements the port.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\TelemetryInterface;
use AntiSpam\Core\Domain\TelemetryEvent;

/**
 * A host that wants counters implements the port itself; the default must collect nothing, so an
 * upgrade can never start counting on someone else's site (ADR-059).
 */
final class StandaloneTelemetry implements TelemetryInterface {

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
