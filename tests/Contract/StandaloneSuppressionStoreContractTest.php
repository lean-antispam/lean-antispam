<?php
/**
 * Standalone suppression store against the shared contract (docs/TESTING.md T5, T14).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Platform\Standalone\Adapter\StandaloneSuppressionStore;
use AntiSpam\Shared\InMemoryCache;
use PHPUnit\Framework\Attributes\Group;

/**
 * Entries live in the cache, hashed with a salt the test shares with the store.
 */
#[Group( 'standalone' )]
final class StandaloneSuppressionStoreContractTest extends SuppressionStoreContract {

	/**
	 * Fresh store over a fresh cache.
	 *
	 * @param int $ttlDays Lifetime in days, 0 for permanent.
	 * @return SuppressionStoreInterface
	 */
	protected function store( int $ttlDays = 0 ): SuppressionStoreInterface {
		return new StandaloneSuppressionStore( new InMemoryCache( $this->clock() ), $this->clock(), 'contract-salt', $ttlDays );
	}
}
