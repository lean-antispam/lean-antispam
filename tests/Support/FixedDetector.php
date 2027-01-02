<?php
/**
 * Test double: detector that reports a preset weight.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Records invocations so the pipeline's ordering and short-circuit can be asserted.
 */
final class FixedDetector implements DetectorInterface {

	/**
	 * Number of inspect() calls.
	 *
	 * @var int
	 */
	public int $calls = 0;

	/**
	 * Builds a detector.
	 *
	 * @param DetectorKey               $key Identity.
	 * @param int                       $weight Reported weight.
	 * @param Reason                    $reason Reported reason.
	 * @param list<SubmissionKind>|null $kinds Supported kinds, null for all.
	 */
	public function __construct(
		private readonly DetectorKey $key,
		private readonly int $weight,
		private readonly Reason $reason = Reason::KeywordScore,
		private readonly ?array $kinds = null
	) {
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return $this->key;
	}

	/**
	 * Kind support.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		return null === $this->kinds || \in_array( $kind, $this->kinds, true );
	}

	/**
	 * Reports the preset weight.
	 *
	 * @param Submission $submission Submission.
	 * @param Context    $context Context.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		unset( $submission, $context );
		++$this->calls;

		return new Detection( $this->key, $this->weight, $this->reason );
	}
}
