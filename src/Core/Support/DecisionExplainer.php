<?php
/**
 * Turns a decision plus the thresholds in force into an `Explanation` (ADR-098, P7.1).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Engine\DecisionPolicy;

/**
 * The reason this exists as a separate object: the same facts are needed by the admin log screen, the
 * `wp antispam explain` command and the export, and the arithmetic must be identical in all three.
 * Nothing here formats anything — adapters do.
 */
final class DecisionExplainer {

	/**
	 * Builds an explainer for a policy.
	 *
	 * @param DecisionPolicy $policy Policy whose thresholds explain the decision.
	 */
	public function __construct( private readonly DecisionPolicy $policy ) {
	}

	/**
	 * Explains one decision.
	 *
	 * @param Decision $decision Decision.
	 * @return Explanation
	 */
	public function explain( Decision $decision ): Explanation {
		return new Explanation( $decision, $this->policy->thresholds() );
	}
}
