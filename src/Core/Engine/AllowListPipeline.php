<?php
/**
 * Short-circuit decorator for the site's allow list (ADR-078).
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Submission;

/**
 * "Never touch this client" has to mean it: an allow match returns Allow before the rate limiter is
 * asked, before any detector runs and before a decision is logged — otherwise an allow-listed client
 * would still consume its own rate budget and fill the log.
 *
 * Wrapping the pipeline instead of editing nine guards keeps the rule in one place: every entry point
 * that goes through the pipeline gets it for free.
 */
final class AllowListPipeline implements PipelineInterface {

	/**
	 * Builds the decorator.
	 *
	 * @param CustomListInterface|null $lists Site allow list, null when the plan does not sell it.
	 * @param PipelineInterface        $inner Inner pipeline.
	 */
	public function __construct(
		private readonly ?CustomListInterface $lists,
		private readonly PipelineInterface $inner
	) {
	}

	/**
	 * Allows the submission when the site's list says so, then delegates.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Decision
	 */
	public function process( Submission $submission, Context $context ): Decision {
		if ( null !== $this->lists && $this->lists->allows( $submission ) ) {
			return Decision::of( Action::Allow, Score::zero() );
		}

		return $this->inner->process( $submission, $context );
	}

	/**
	 * Detector keys of the inner pipeline.
	 *
	 * @return list<\AntiSpam\Core\Domain\DetectorKey>
	 */
	public function detectorKeys(): array {
		return $this->inner->detectorKeys();
	}
}
