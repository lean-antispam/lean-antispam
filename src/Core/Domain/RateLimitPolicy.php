<?php
/**
 * Rate limit shape: how many events per window.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Windows are sliding/fixed at the adapter's discretion; both must stay ≥ 1 second.
 */
final class RateLimitPolicy {

	/**
	 * Builds a policy.
	 *
	 * @param int $limit Events per window, ≥ 1.
	 * @param int $windowSeconds Window length, ≥ 1.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		private readonly int $limit,
		private readonly int $windowSeconds
	) {
		if ( $limit < 1 ) {
			throw new InvalidArgumentException( 'Rate limit must allow at least one event.' );
		}

		if ( $windowSeconds < 1 ) {
			throw new InvalidArgumentException( 'Rate limit window must be at least one second.' );
		}
	}

	/**
	 * Default comment/registration policy: 5 events per 10 minutes.
	 *
	 * @return self
	 */
	public static function default(): self {
		return new self( 5, 600 );
	}

	/**
	 * Allowed events per window.
	 *
	 * @return int
	 */
	public function limit(): int {
		return $this->limit;
	}

	/**
	 * Window length in seconds.
	 *
	 * @return int
	 */
	public function windowSeconds(): int {
		return $this->windowSeconds;
	}
}
