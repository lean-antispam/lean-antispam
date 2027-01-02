<?php
/**
 * Licence for a standalone host: the key comes from the host's configuration.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Shared\SignedLicenseKey;

/**
 * Verification is the same `SignedLicenseKey` the WordPress adapter uses, so a key bought for a
 * WordPress site also works in a queue worker or a SaaS host — the vendor sells a plan, not a
 * platform. A host that sells nothing binds the null provider instead of this one.
 */
final class StandaloneLicenseProvider implements LicenseProviderInterface {

	/**
	 * Builds the provider.
	 *
	 * @param SignedLicenseKey $keys Verifier configured with the vendor public key.
	 * @param string|null      $key Key from the host's configuration.
	 */
	public function __construct(
		private readonly SignedLicenseKey $keys,
		private readonly ?string $key
	) {
	}

	/**
	 * Entitlement of the configured key.
	 *
	 * @return Entitlement
	 */
	public function entitlement(): Entitlement {
		return $this->keys->entitlementFor( $this->key );
	}
}
