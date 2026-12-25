<?php
/**
 * Test double: a real window with a call meter on it (ADR-107).
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;

/**
 * The property that matters for the early layer is not "was it refused" but "how many writes did it
 * cost", so the meter is the point of this double: `peek` must cost nothing and `consume` must stop
 * happening once the window is spent.
 */
final class CountingRateLimiter implements RateLimiterInterface {

	/**
	 * Reads performed.
	 *
	 * @var int
	 */
	public int $peeks = 0;

	/**
	 * Writes performed — the number a flood must not grow.
	 *
	 * @var int
	 */
	public int $consumed = 0;

	/**
	 * Counters, per bucket key.
	 *
	 * @var array<string,int>
	 */
	private array $counts = array();

	/**
	 * Builds the double.
	 *
	 * @param bool $fail Whether every call should throw.
	 */
	public function __construct( private readonly bool $fail = false ) {
	}

	/**
	 * Spends from the window.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 *
	 * @throws \RuntimeException When the double is told to fail.
	 */
	public function consume( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		if ( $this->fail ) {
			throw new \RuntimeException( 'limiter unavailable' );
		}

		++$this->consumed;

		$count                         = ( $this->counts[ $key->value() ] ?? 0 ) + 1;
		$this->counts[ $key->value() ] = $count;

		return $count > $policy->limit()
			? RateLimitResult::denied( $policy->windowSeconds() )
			: RateLimitResult::allowed( $policy->limit() - $count );
	}

	/**
	 * Reads the window without spending.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 *
	 * @throws \RuntimeException When the double is told to fail.
	 */
	public function peek( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		if ( $this->fail ) {
			throw new \RuntimeException( 'limiter unavailable' );
		}

		++$this->peeks;

		$count = $this->counts[ $key->value() ] ?? 0;

		return $count > $policy->limit()
			? RateLimitResult::denied( $policy->windowSeconds() )
			: RateLimitResult::allowed( \max( 0, $policy->limit() - $count ) );
	}
}
