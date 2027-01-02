<?php
/**
 * Rate limiting for a database-less host: bucket state in the injected PSR-16 cache.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;
use Psr\Clock\ClockInterface;

/**
 * Scope of the limit equals scope of the cache: a per-process cache limits one process, a shared
 * Redis cache limits the whole cluster. Nothing is stored about the subject except its hashed key.
 */
final class StandaloneRateLimiter implements RateLimiterInterface {

	/**
	 * Cache key prefix, so limiter buckets never collide with suppression keys.
	 */
	private const PREFIX = 'antispam.rate.';

	/**
	 * Builds the limiter.
	 *
	 * @param CacheInterface $cache Bucket storage.
	 * @param ClockInterface $clock Injected clock.
	 */
	public function __construct(
		private readonly CacheInterface $cache,
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Consumes one unit from the bucket.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function consume( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		$cacheKey = self::PREFIX . $key->value();
		$now      = $this->clock->now()->getTimestamp();
		$stored   = $this->cache->get( $cacheKey );
		$left     = \is_array( $stored ) && \is_int( $stored['left'] ?? null ) ? $stored['left'] : null;
		$reset    = \is_array( $stored ) && \is_int( $stored['reset'] ?? null ) ? $stored['reset'] : null;

		if ( null === $left || null === $reset || $now >= $reset ) {
			$left  = $policy->limit();
			$reset = $now + $policy->windowSeconds();
		}

		$ttl = \max( 1, $reset - $now );

		if ( $left <= 0 ) {
			$this->cache->set(
				$cacheKey,
				array(
					'left'  => $left,
					'reset' => $reset,
				),
				$ttl
			);

			return RateLimitResult::denied( $ttl );
		}

		--$left;

		$this->cache->set(
			$cacheKey,
			array(
				'left'  => $left,
				'reset' => $reset,
			),
			$ttl
		);

		return RateLimitResult::allowed( $left );
	}

	/**
	 * Reads the bucket without spending from it.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function peek( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		$stored = $this->cache->get( self::PREFIX . $key->value() );
		$now    = $this->clock->now()->getTimestamp();
		$left   = \is_array( $stored ) && \is_int( $stored['left'] ?? null ) ? $stored['left'] : null;
		$reset  = \is_array( $stored ) && \is_int( $stored['reset'] ?? null ) ? $stored['reset'] : null;

		if ( null === $left || null === $reset || $now >= $reset ) {
			return RateLimitResult::allowed( $policy->limit() );
		}

		if ( $left <= 0 ) {
			return RateLimitResult::denied( \max( 1, $reset - $now ) );
		}

		return RateLimitResult::allowed( $left );
	}
}
