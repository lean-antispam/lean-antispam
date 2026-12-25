<?php
/**
 * Stops calling a failing remote port instead of retrying on every request (T9.17).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use InvalidArgumentException;
use Psr\Clock\ClockInterface;

/**
 * State lives in memory here; persistence across requests is the adapter's job.
 */
final class CircuitBreaker {

	/**
	 * Whether the half-open probe is already in flight.
	 *
	 * @var bool
	 */
	private bool $probeInFlight = false;

	/**
	 * Failure timestamps inside the current window.
	 *
	 * @var list<int>
	 */
	private array $failures = array();

	/**
	 * When the breaker opened, or null.
	 *
	 * @var int|null
	 */
	private ?int $openedAt = null;

	/**
	 * Builds a breaker.
	 *
	 * @param ClockInterface $clock Injected clock.
	 * @param int            $failureThreshold Failures before opening.
	 * @param int            $windowSeconds Window in which failures are counted.
	 * @param int            $cooldownSeconds Time before a half-open probe.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		private readonly ClockInterface $clock,
		private readonly int $failureThreshold = 5,
		private readonly int $windowSeconds = 60,
		private readonly int $cooldownSeconds = 300
	) {
		if ( $failureThreshold < 1 || $windowSeconds < 1 || $cooldownSeconds < 1 ) {
			throw new InvalidArgumentException( 'Circuit breaker parameters must be positive.' );
		}
	}

	/**
	 * Current state, advancing Open → HalfOpen when the cooldown elapsed.
	 *
	 * @return CircuitState
	 */
	public function state(): CircuitState {
		if ( null === $this->openedAt ) {
			return CircuitState::Closed;
		}

		return $this->now() - $this->openedAt < $this->cooldownSeconds
			? CircuitState::Open
			: CircuitState::HalfOpen;
	}

	/**
	 * Whether calls must be skipped right now.
	 *
	 * @return bool
	 */
	public function isOpen(): bool {
		return CircuitState::Open === $this->state();
	}

	/**
	 * Whether a single probe call may be attempted.
	 *
	 * @return bool
	 */
	public function allowsProbe(): bool {
		if ( CircuitState::Closed === $this->state() ) {
			return true;
		}

		if ( CircuitState::Open === $this->state() || $this->probeInFlight ) {
			return false;
		}

		$this->probeInFlight = true;

		return true;
	}

	/**
	 * Records a successful call: closes the breaker and clears the counter.
	 *
	 * @return void
	 */
	public function recordSuccess(): void {
		$this->failures      = array();
		$this->openedAt      = null;
		$this->probeInFlight = false;
	}

	/**
	 * Records a failed call: opens the breaker once the threshold is reached.
	 *
	 * @return void
	 */
	public function recordFailure(): void {
		$now = $this->now();

		$this->probeInFlight = false;
		$this->failures[]    = $now;
		$this->failures      = \array_values(
			\array_filter(
				$this->failures,
				fn ( int $timestamp ): bool => $now - $timestamp <= $this->windowSeconds
			)
		);

		if ( \count( $this->failures ) >= $this->failureThreshold ) {
			$this->openedAt = $now;
			$this->failures = array();
		}
	}

	/**
	 * Seconds until a half-open probe is allowed.
	 *
	 * @return int
	 */
	public function retryAfterSeconds(): int {
		if ( null === $this->openedAt || CircuitState::HalfOpen === $this->state() ) {
			return 0;
		}

		return \max( 0, $this->cooldownSeconds - ( $this->now() - $this->openedAt ) );
	}

	/**
	 * Current unix timestamp from the injected clock.
	 *
	 * @return int
	 */
	private function now(): int {
		return $this->clock->now()->getTimestamp();
	}
}
