<?php
/**
 * Which build is this? The one question a paid gate must ask before anything else (ADR-083).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\PlanMatrix;

/**
 * A `.org` build ships no add-on, so nothing declares plan rows and `PlanMatrix` resolves to an empty
 * table: nothing is sold, and there is no flag to flip at runtime, no branch to forget, and nothing
 * in the archive that a reviewer could call a locked feature (ADR-083, ADR-084).
 *
 * This class only answers the questions the UI needs, so screens stay honest: a licence field that
 * cannot unlock anything is worse than no licence field.
 */
final class Edition {

	/**
	 * Whether this build sells any paid plan at all.
	 *
	 * @return bool
	 */
	public static function hasPaidFeatures(): bool {
		$matrix = new PlanMatrix();

		foreach ( Plan::cases() as $plan ) {
			if ( array() !== $matrix->featuresOf( $plan ) ) {
				return true;
			}
		}

		return false;
	}
}
