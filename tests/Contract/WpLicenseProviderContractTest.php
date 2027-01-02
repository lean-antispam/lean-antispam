<?php
/**
 * WordPress licence provider against the shared contract (docs/TESTING.md T5).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Pro\WpLicenseProvider;

/**
 * The key lives in one option; the public key is replaced with the test keypair's. The provider
 * itself belongs to the add-on since ADR-084 — the contract is unchanged, which is the point.
 */
final class WpLicenseProviderContractTest extends LicenseProviderContract {

	/**
	 * Provider reading the option store.
	 *
	 * @param string|null $key Key to store, null for none.
	 * @return LicenseProviderInterface
	 */
	protected function provider( ?string $key ): LicenseProviderInterface {
		$this->options()->set( WpLicenseProvider::OPTION, $key ?? '' );

		return new WpLicenseProvider( null, $this->factory()->publicKey() );
	}
}
