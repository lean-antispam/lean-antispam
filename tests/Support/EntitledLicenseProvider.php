<?php
/**
 * Test double: a licence provider that reports a fixed entitlement (ADR-099).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;

/**
 * The command asks one question — "which plan is in force" — and this fake answers it without a key,
 * a clock or a public key, so the plan gate can be tested in both directions.
 */
final class EntitledLicenseProvider implements LicenseProviderInterface {

	/**
	 * Builds the fake.
	 *
	 * @param Entitlement|null $entitlement Entitlement to report; Free by default.
	 */
	public function __construct( private readonly ?Entitlement $entitlement = null ) {
	}

	/**
	 * The entitlement under test.
	 *
	 * @return Entitlement
	 */
	public function entitlement(): Entitlement {
		return $this->entitlement ?? Entitlement::of( Plan::Free, LicenseStatus::Missing );
	}
}
