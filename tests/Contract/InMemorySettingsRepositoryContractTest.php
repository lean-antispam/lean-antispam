<?php
/**
 * In-memory settings repository against the shared contract (docs/TESTING.md T5).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Tests\Support\InMemorySettingsRepository;

/**
 * Reference implementation: proves the contract is satisfiable without a platform.
 */
final class InMemorySettingsRepositoryContractTest extends SettingsRepositoryContract {

	/**
	 * Fresh in-memory repository.
	 *
	 * @return SettingsRepositoryInterface
	 */
	protected function repository(): SettingsRepositoryInterface {
		return new InMemorySettingsRepository();
	}
}
