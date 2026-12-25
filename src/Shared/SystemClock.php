<?php
/**
 * Wall-clock implementation of the injected clock port.
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Clock\ClockInterface;

/**
 * Lives in Shared, not Core: Core must receive time, never ask the OS for it (T1.10).
 */
final class SystemClock implements ClockInterface {

	/**
	 * Current UTC time.
	 *
	 * @return DateTimeImmutable
	 */
	public function now(): DateTimeImmutable {
		return new DateTimeImmutable( 'now', new DateTimeZone( 'UTC' ) );
	}
}
