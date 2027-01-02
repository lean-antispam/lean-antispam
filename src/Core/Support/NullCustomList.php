<?php
/**
 * No lists: the answer every entry point gets when the plan does not sell them (ADR-078).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Core\Domain\Submission;

/**
 * Deliberately not `null` everywhere: a Free site still runs the same pipeline, it just always gets
 * "not on the list", and no query is made to find that out.
 */
final class NullCustomList implements CustomListInterface {

	/**
	 * Nothing is allow-listed.
	 *
	 * @param Submission $submission Submission.
	 * @return bool
	 */
	public function allows( Submission $submission ): bool {
		unset( $submission );

		return false;
	}

	/**
	 * Nothing is deny-listed.
	 *
	 * @param Submission $submission Submission.
	 * @return list<string>
	 */
	public function denies( Submission $submission ): array {
		unset( $submission );

		return array();
	}
}
