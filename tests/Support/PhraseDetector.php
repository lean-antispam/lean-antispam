<?php
/**
 * Test double: detector that blocks exactly the submissions containing a phrase.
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
 * `FixedDetector` answers the same weight for every row, which is what a test of ordering wants and
 * exactly what a test of *selection* must not use: a cleanup test needs five rows to be flagged and
 * five to be left alone, so the verdict has to depend on the row.
 */
final class PhraseDetector implements DetectorInterface {

	/**
	 * Builds the detector.
	 *
	 * @param DetectorKey $key Identity.
	 * @param string      $phrase Text that makes a row suspicious.
	 * @param int         $weight Weight reported when the phrase is present.
	 */
	public function __construct(
		private readonly DetectorKey $key,
		private readonly string $phrase,
		private readonly int $weight = 100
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
	 * Every kind can carry text.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return bool
	 */
	public function supports( SubmissionKind $kind ): bool {
		return true;
	}

	/**
	 * Weight when the phrase is there, zero when it is not.
	 *
	 * @param Submission $submission Row under test.
	 * @param Context    $context Ambient facts.
	 * @return Detection
	 */
	public function inspect( Submission $submission, Context $context ): Detection {
		$found = \str_contains( $submission->content()->text(), $this->phrase );

		return new Detection( $this->key, $found ? $this->weight : 0, Reason::KeywordScore );
	}
}
