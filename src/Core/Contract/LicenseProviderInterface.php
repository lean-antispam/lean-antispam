<?php
/**
 * Licensing port: what the site paid for and whether that entitlement still holds (ADR-009).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\Entitlement;

/**
 * The adapter — Freemius, Paddle, a signed key file on a standalone host — owns keys, network calls,
 * caching and time. Core asks one question only, and a platform with no billing returns
 * `Entitlement::free()` from `NullLicenseProvider` instead of pretending to be licensed.
 */
interface LicenseProviderInterface {

	/**
	 * Current entitlement. Must never throw: an unreachable licence server is a state, not an error.
	 *
	 * @return Entitlement
	 */
	public function entitlement(): Entitlement;
}
