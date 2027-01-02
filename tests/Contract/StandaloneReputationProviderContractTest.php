<?php
/**
 * Standalone reputation provider against the shared contract (ADR-004, ADR-270).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Platform\Standalone\Adapter\StandaloneReputationProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * No endpoint, no call: the standalone host answers "not configured".
 */
#[Group( 'standalone' )]
final class StandaloneReputationProviderContractTest extends ReputationProviderContract {

	/**
	 * The provider under test.
	 *
	 * @return ReputationProviderInterface
	 */
	protected function provider(): ReputationProviderInterface {
		return new StandaloneReputationProvider();
	}
}
