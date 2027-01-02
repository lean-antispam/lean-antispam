<?php
/**
 * Standalone rate limiter against the shared contract (docs/TESTING.md T5, T9.11).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Platform\Standalone\Adapter\StandaloneRateLimiter;
use AntiSpam\Shared\InMemoryCache;
use PHPUnit\Framework\Attributes\Group;

/**
 * Buckets live in the cache, on the very clock the contract advances.
 */
#[Group( 'standalone' )]
final class StandaloneRateLimiterContractTest extends RateLimiterContract {

	/**
	 * Fresh limiter over a fresh cache and the shared clock.
	 *
	 * @return RateLimiterInterface
	 */
	protected function limiter(): RateLimiterInterface {
		return new StandaloneRateLimiter( new InMemoryCache( $this->clock() ), $this->clock() );
	}
}
