<?php
/**
 * Port: how often this site has already stopped a subject, and a text (ADR-094).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\Subject;

/**
 * The site's own history, read as a signal. Whoever implements this owns the storage question; the
 * detectors only ask "how many times" — and every count is a count of *already blocked* submissions,
 * so a quiet site answers zero and behaves exactly as it did before the feature existed.
 *
 * Implementations must not throw: a storage failure is a zero, never a blocked visitor (fail-open).
 */
interface StrikeLedgerInterface {

	/**
	 * Decisions that stopped this subject inside the window.
	 *
	 * @param Subject $subject Hashed subject of the submission.
	 * @param int     $window_seconds How far back to look.
	 * @return int
	 */
	public function strikes( Subject $subject, int $window_seconds ): int;

	/**
	 * Times this exact body was stopped inside the window.
	 *
	 * @param string $fingerprint Content fingerprint (see `Support\ContentFingerprint`).
	 * @param int    $window_seconds How far back to look.
	 * @return int
	 */
	public function repeats( string $fingerprint, int $window_seconds ): int;
}
