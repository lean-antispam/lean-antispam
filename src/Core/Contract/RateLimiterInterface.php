<?php
/**
 * Port: per-subject event throttling.
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;

/**
 * Adapters must increment atomically — a read-then-write race breaks the limit (T9.11).
 */
interface RateLimiterInterface {

	/**
	 * Consumes one unit from the bucket.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function consume( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult;

	/**
	 * Reads the bucket without spending from it.
	 *
	 * The early layer asks first and spends second (ADR-107): a request that is already over its window
	 * must cost one read and no write, otherwise a flood turns into a write flood.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function peek( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult;
}
