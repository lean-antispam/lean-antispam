<?php
/**
 * Token-bucket rate limiter kept in process memory.
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;
use Psr\Clock\ClockInterface;

/**
 * In-memory state only: the persistent adapter (S4) must use an atomic increment instead (T9.11).
 */
final class InMemoryRateLimiter implements RateLimiterInterface {

	/**
	 * Bucket state: key => [tokens left, window reset timestamp].
	 *
	 * @var array<string, array{0:int,1:int}>
	 */
	private array $buckets = array();

	/**
	 * Builds the limiter.
	 *
	 * @param ClockInterface $clock Injected clock.
	 */
	public function __construct( private readonly ClockInterface $clock ) {
	}

	/**
	 * Consumes one unit from the bucket.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function consume( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		$bucketKey = $key->value();
		$now       = $this->clock->now()->getTimestamp();
		$bucket    = $this->buckets[ $bucketKey ] ?? null;

		if ( null === $bucket || $now >= $bucket[1] ) {
			$bucket = array( $policy->limit(), $now + $policy->windowSeconds() );
		}

		if ( $bucket[0] <= 0 ) {
			$this->buckets[ $bucketKey ] = $bucket;

			return RateLimitResult::denied( \max( 1, $bucket[1] - $now ) );
		}

		--$bucket[0];
		$this->buckets[ $bucketKey ] = $bucket;

		return RateLimitResult::allowed( $bucket[0] );
	}

	/**
	 * Reads the bucket without spending from it.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function peek( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		$now    = $this->clock->now()->getTimestamp();
		$bucket = $this->buckets[ $key->value() ] ?? null;

		if ( null === $bucket || $now >= $bucket[1] ) {
			return RateLimitResult::allowed( $policy->limit() );
		}

		if ( $bucket[0] <= 0 ) {
			return RateLimitResult::denied( \max( 1, $bucket[1] - $now ) );
		}

		return RateLimitResult::allowed( $bucket[0] );
	}
}
