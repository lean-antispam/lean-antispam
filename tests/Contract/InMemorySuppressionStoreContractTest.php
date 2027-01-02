<?php
/**
 * In-memory suppression store against the shared contract (docs/TESTING.md T5).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Tests\Support\InMemorySuppressionStore;

/**
 * Reference implementation: proves the contract without a platform.
 */
final class InMemorySuppressionStoreContractTest extends SuppressionStoreContract {

	/**
	 * Fresh store over the shared clock.
	 *
	 * @param int $ttlDays Lifetime in days, 0 for permanent.
	 * @return SuppressionStoreInterface
	 */
	protected function store( int $ttlDays = 0 ): SuppressionStoreInterface {
		return new InMemorySuppressionStore( $this->clock(), 'test-salt', $ttlDays );
	}
}
