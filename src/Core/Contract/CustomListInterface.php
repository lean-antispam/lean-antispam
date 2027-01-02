<?php
/**
 * Port: the site's own allow/deny lists (ADR-078).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\Submission;

/**
 * Two operations, because they mean two different things: an allow match short-circuits everything (the
 * site owner said "never touch"), a deny match is a strong signal that still goes through the pipeline.
 *
 * Implementations must be free of I/O outside their own storage and must answer without throwing — a
 * broken list is an empty list, never a blocked visitor (ADR-010).
 */
interface CustomListInterface {

	/**
	 * Whether the submission matches the site's allow list.
	 *
	 * @param Submission $submission Submission under test.
	 * @return bool
	 */
	public function allows( Submission $submission ): bool;

	/**
	 * Deny patterns that match the submission, as written by the site owner.
	 *
	 * @param Submission $submission Submission under test.
	 * @return list<string>
	 */
	public function denies( Submission $submission ): array;
}
