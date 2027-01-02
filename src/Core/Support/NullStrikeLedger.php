<?php
/**
 * The ledger a build without the add-on has: it never stopped anything, so every answer is zero.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\StrikeLedgerInterface;
use AntiSpam\Core\Domain\Subject;

/**
 * WordPress.org build and standalone default. Both features that read the ledger are the add-on's
 * (ADR-094), so this class existing is the reason a catalog install has no `if` around them: the
 * detectors ask, get zero, and score nothing.
 */
final class NullStrikeLedger implements StrikeLedgerInterface {

	/**
	 * Never any history.
	 *
	 * @param Subject $subject Hashed subject.
	 * @param int     $window_seconds Window.
	 * @return int
	 */
	public function strikes( Subject $subject, int $window_seconds ): int {
		unset( $subject, $window_seconds );

		return 0;
	}

	/**
	 * Never any history.
	 *
	 * @param string $fingerprint Content fingerprint.
	 * @param int    $window_seconds Window.
	 * @return int
	 */
	public function repeats( string $fingerprint, int $window_seconds ): int {
		unset( $fingerprint, $window_seconds );

		return 0;
	}
}
