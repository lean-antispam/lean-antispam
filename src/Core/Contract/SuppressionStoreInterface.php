<?php
/**
 * Port: allow/deny lists ("this email is always fine").
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;

/**
 * Suppressions are keyed by hashed subject and scoped to a site where the platform allows it.
 */
interface SuppressionStoreInterface {

	/**
	 * Whether the subject is suppressed at this site.
	 *
	 * @param Subject $subject Hashed subject.
	 * @param Context $context Ambient facts.
	 * @return bool
	 */
	public function isSuppressed( Subject $subject, Context $context ): bool;

	/**
	 * Adds a suppression.
	 *
	 * @param Subject $subject Hashed subject.
	 * @param Context $context Ambient facts.
	 * @param Reason  $reason Why it was suppressed.
	 * @return void
	 */
	public function suppress( Subject $subject, Context $context, Reason $reason ): void;
}
