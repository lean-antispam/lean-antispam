<?php
/**
 * Port: one signal producer (docs/ARCHITECTURE.md §4, ADR-005).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Implementations must be pure: no I/O, no globals, deterministic under the injected clock.
 */
interface DetectorInterface {

	/**
	 * Stable identity used in logs, reports and configuration.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey;

	/**
	 * Whether this detector applies to the submission kind.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool;

	/**
	 * Inspects the submission and reports what it found.
	 *
	 * @param Submission $submission Submission under test.
	 * @param Context    $context Ambient facts.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection;
}
