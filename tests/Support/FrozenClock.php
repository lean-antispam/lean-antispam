<?php
/**
 * Test double: a clock frozen at a fixed instant (ADR-008).
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Tests never call sleep(); they advance this clock instead.
 */
final class FrozenClock implements ClockInterface {

	/**
	 * Fixed instant.
	 *
	 * @var DateTimeImmutable
	 */
	private DateTimeImmutable $now;

	/**
	 * Builds a frozen clock.
	 *
	 * @param string $instant ISO-8601 instant.
	 */
	public function __construct( string $instant = '2026-01-01T00:00:00+00:00' ) {
		$this->now = new DateTimeImmutable( $instant );
	}

	/**
	 * Current frozen instant.
	 *
	 * @return DateTimeImmutable
	 */
	public function now(): DateTimeImmutable {
		return $this->now;
	}

	/**
	 * Moves the clock forward.
	 *
	 * @param int $seconds Seconds to advance.
	 * @return void
	 */
	public function advance( int $seconds ): void {
		$this->now = $this->now->modify( '+' . $seconds . ' seconds' );
	}
}
