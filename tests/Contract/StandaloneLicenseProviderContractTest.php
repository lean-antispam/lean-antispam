<?php
/**
 * Standalone licence provider against the shared contract (docs/TESTING.md T5, S9).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Platform\Standalone\Adapter\StandaloneLicenseProvider;
use AntiSpam\Shared\SignedLicenseKey;
use AntiSpam\Shared\SystemClock;
use PHPUnit\Framework\Attributes\Group;

/**
 * Same verifier as WordPress, configured from the host's config instead of an option.
 */
#[Group( 'standalone' )]
final class StandaloneLicenseProviderContractTest extends LicenseProviderContract {

	/**
	 * Provider over the shared verifier.
	 *
	 * @param string|null $key Key from configuration, null for none.
	 * @return LicenseProviderInterface
	 */
	protected function provider( ?string $key ): LicenseProviderInterface {
		return new StandaloneLicenseProvider( new SignedLicenseKey( new SystemClock(), $this->factory()->publicKey() ), $key );
	}
}
