<?php
/**
 * Test double: rate limiter that returns a preset result.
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
 * Records consumed keys so a test can assert what the pipeline throttled.
 */
final class FixedRateLimiter implements RateLimiterInterface {

	/**
	 * Consumed keys.
	 *
	 * @var list<string>
	 */
	public array $consumed = array();

	/**
	 * Buckets read without spending.
	 *
	 * @var list<string>
	 */
	public array $peeked = array();

	/**
	 * Builds the limiter.
	 *
	 * @param RateLimitResult $result Result returned for every call.
	 */
	public function __construct( private readonly RateLimitResult $result ) {
	}

	/**
	 * Records and returns the preset result.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function consume( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		unset( $policy );

		$this->consumed[] = $key->value();

		return $this->result;
	}

	/**
	 * Reads the bucket without spending.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function peek( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		unset( $policy );

		$this->peeked[] = $key->value();

		return $this->result;
	}
}
