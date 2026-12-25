<?php
/**
 * Port: runs detectors and produces a decision (docs/ARCHITECTURE.md §6).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Submission;

/**
 * Construction is done by a concrete factory (ADR-017): a static factory in the interface
 * would force every implementation into one construction strategy.
 */
interface PipelineInterface {

	/**
	 * Scores one submission.
	 *
	 * @param Submission $submission Submission under test.
	 * @param Context    $context Ambient facts.
	 * @return Decision
	 */
	public function process( Submission $submission, Context $context ): Decision;

	/**
	 * Detector keys in execution order, for diagnostics.
	 *
	 * @return list<DetectorKey>
	 */
	public function detectorKeys(): array;
}
