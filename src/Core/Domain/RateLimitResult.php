<?php
/**
 * Outcome of consuming one unit from a rate limit bucket.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Adapters must return `denied()` with a retry hint so clients can back off (T8.14, T10).
 */
final class RateLimitResult {

	/**
	 * Builds a result.
	 *
	 * @param bool $allowed Whether the event may proceed.
	 * @param int  $remaining Events left in the window.
	 * @param int  $retryAfterSeconds Hint for denied callers.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	private function __construct(
		private readonly bool $allowed,
		private readonly int $remaining,
		private readonly int $retryAfterSeconds
	) {
		if ( $remaining < 0 ) {
			throw new InvalidArgumentException( 'Remaining events cannot be negative.' );
		}

		if ( $retryAfterSeconds < 0 ) {
			throw new InvalidArgumentException( 'Retry-after cannot be negative.' );
		}
	}

	/**
	 * Event allowed.
	 *
	 * @param int $remaining Events left.
	 * @return self
	 */
	public static function allowed( int $remaining ): self {
		return new self( true, $remaining, 0 );
	}

	/**
	 * Event denied.
	 *
	 * @param int $retryAfterSeconds Seconds until the client may retry.
	 * @return self
	 */
	public static function denied( int $retryAfterSeconds ): self {
		return new self( false, 0, $retryAfterSeconds );
	}

	/**
	 * Whether the event may proceed.
	 *
	 * @return bool
	 */
	public function isAllowed(): bool {
		return $this->allowed;
	}

	/**
	 * Events left in the window.
	 *
	 * @return int
	 */
	public function remaining(): int {
		return $this->remaining;
	}

	/**
	 * Retry hint in seconds.
	 *
	 * @return int
	 */
	public function retryAfterSeconds(): int {
		return $this->retryAfterSeconds;
	}
}
