<?php
/**
 * Usage telemetry port: opt-in, local by default.
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\TelemetryEvent;

/**
 * Implementations must do **nothing** — no reads, no writes, no network — while `isEnabled()` is
 * false; that is the whole privacy promise (ADR-040, ADR-059). Core never knows where an event
 * goes, if it goes anywhere at all.
 */
interface TelemetryInterface {

	/**
	 * Whether the site owner opted in.
	 *
	 * @return bool
	 */
	public function isEnabled(): bool;

	/**
	 * Records one event. A disabled implementation returns without touching storage.
	 *
	 * @param TelemetryEvent $event Event to record.
	 * @return void
	 */
	public function record( TelemetryEvent $event ): void;
}
