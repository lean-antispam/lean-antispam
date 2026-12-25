<?php
/**
 * Degradation policy when a remote port is unavailable (ADR-010).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Fail-open is the default: a downed provider must never block a checkout.
 */
enum FailMode: string {

	case FailOpen   = 'fail_open';
	case FailClosed = 'fail_closed';

	/**
	 * Action to take for an unscoreable submission under this mode.
	 *
	 * @return Action
	 */
	public function degradedAction(): Action {
		return self::FailClosed === $this ? Action::Review : Action::Allow;
	}
}
