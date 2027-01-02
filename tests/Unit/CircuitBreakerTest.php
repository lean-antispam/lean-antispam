<?php
/**
 * Unit tests for the circuit breaker (docs/TESTING.md T2 and T9.17).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Support\CircuitBreaker;
use AntiSpam\Core\Support\CircuitState;
use AntiSpam\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

/**
 * Closed → Open → HalfOpen → Closed, driven by a frozen clock (never sleep()).
 */
final class CircuitBreakerTest extends TestCase {

	/**
	 * Starts closed and allows calls.
	 *
	 * @return void
	 */
	public function test_starts_closed(): void {
		$breaker = $this->breaker();

		self::assertSame( CircuitState::Closed, $breaker->state() );
		self::assertFalse( $breaker->isOpen() );
		self::assertTrue( $breaker->allowsProbe() );
		self::assertSame( 0, $breaker->retryAfterSeconds() );
	}

	/**
	 * Opens after the failure threshold inside the window.
	 *
	 * @return void
	 */
	public function test_opens_after_threshold(): void {
		$breaker = $this->breaker();

		for ( $attempt = 0; $attempt < 3; $attempt++ ) {
			$breaker->recordFailure();
		}

		self::assertSame( CircuitState::Open, $breaker->state() );
		self::assertTrue( $breaker->isOpen() );
		self::assertFalse( $breaker->allowsProbe() );
		self::assertSame( 300, $breaker->retryAfterSeconds() );
	}

	/**
	 * Old failures outside the window do not open the breaker.
	 *
	 * @return void
	 */
	public function test_forgets_failures_outside_window(): void {
		$clock   = new FrozenClock();
		$breaker = new CircuitBreaker( $clock, 3, 60, 300 );

		$breaker->recordFailure();
		$breaker->recordFailure();
		$clock->advance( 120 );
		$breaker->recordFailure();

		self::assertSame( CircuitState::Closed, $breaker->state() );
	}

	/**
	 * After the cooldown a single probe is allowed.
	 *
	 * @return void
	 */
	public function test_half_open_allows_one_probe(): void {
		$clock   = new FrozenClock();
		$breaker = new CircuitBreaker( $clock, 2, 60, 300 );

		$breaker->recordFailure();
		$breaker->recordFailure();
		self::assertTrue( $breaker->isOpen() );

		$clock->advance( 301 );

		self::assertSame( CircuitState::HalfOpen, $breaker->state() );
		self::assertTrue( $breaker->allowsProbe() );
		self::assertFalse( $breaker->allowsProbe() );
	}

	/**
	 * A successful probe closes the breaker and resets counters.
	 *
	 * @return void
	 */
	public function test_success_closes_breaker(): void {
		$clock   = new FrozenClock();
		$breaker = new CircuitBreaker( $clock, 2, 60, 300 );

		$breaker->recordFailure();
		$breaker->recordFailure();
		$clock->advance( 301 );
		$breaker->allowsProbe();
		$breaker->recordSuccess();

		self::assertSame( CircuitState::Closed, $breaker->state() );
		self::assertTrue( $breaker->allowsProbe() );

		$breaker->recordFailure();

		self::assertSame( CircuitState::Closed, $breaker->state() );
	}

	/**
	 * Breaker with a threshold of three.
	 *
	 * @return CircuitBreaker
	 */
	private function breaker(): CircuitBreaker {
		return new CircuitBreaker( new FrozenClock(), 3, 60, 300 );
	}
}
