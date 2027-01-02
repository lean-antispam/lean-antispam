<?php
/**
 * WordPress reputation provider against the shared contract (ADR-004, ADR-270).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Platform\WordPress\Adapter\WpReputationProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemorySettingsRepository;

/**
 * With no key configured the provider must not reach the network at all.
 */
final class WpReputationProviderContractTest extends ReputationProviderContract {

	/**
	 * The provider under test, on an installation with no API key.
	 *
	 * @return ReputationProviderInterface
	 */
	protected function provider(): ReputationProviderInterface {
		return new WpReputationProvider(
			new InMemorySettingsRepository(),
			new FrozenClock()
		);
	}
}
