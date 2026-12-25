<?php
/**
 * Validity of the licence behind a plan.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Split from `Plan` on purpose: a paid plan with an `Expired` status must degrade to Free, and a
 * single enum could not express "what was bought" and "what is still valid" separately.
 */
enum LicenseStatus: string {

	case Active  = 'active';
	case Trial   = 'trial';
	case Expired = 'expired';
	case Revoked = 'revoked';
	case Invalid = 'invalid';
	case Missing = 'missing';

	/**
	 * Whether the plan behind this status may be used right now.
	 *
	 * @return bool
	 */
	public function isEntitled(): bool {
		return self::Active === $this || self::Trial === $this;
	}
}
