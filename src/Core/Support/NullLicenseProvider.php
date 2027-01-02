<?php
/**
 * Licensing for hosts that sell nothing: the site is on Free, and that is a valid answer.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;

/**
 * Registering this instead of an adapter is what a non-commercial install does, so no code path may
 * treat "nobody asked" as a broken licence.
 */
final class NullLicenseProvider implements LicenseProviderInterface {

	/**
	 * Free, no licence configured.
	 *
	 * @return Entitlement
	 */
	public function entitlement(): Entitlement {
		return Entitlement::free();
	}
}
