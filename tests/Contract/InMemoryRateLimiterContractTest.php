<?php
/**
 * In-memory rate limiter against the shared contract (docs/TESTING.md T5).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Shared\InMemoryRateLimiter;

/**
 * Reference implementation: proves the contract without a platform.
 */
final class InMemoryRateLimiterContractTest extends RateLimiterContract {

	/**
	 * Fresh limiter over the shared frozen clock.
	 *
	 * @return RateLimiterInterface
	 */
	protected function limiter(): RateLimiterInterface {
		return new InMemoryRateLimiter( $this->clock() );
	}
}
