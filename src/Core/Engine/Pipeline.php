<?php
/**
 * Chain of responsibility over detectors with a short-circuit on block (docs/ARCHITECTURE.md §6).
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\DetectorInterface;
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Submission;

/**
 * Deterministic by construction: detectors run in key order, and time comes from Context.
 */
final class Pipeline implements PipelineInterface {

	/**
	 * Registered detectors, ordered by key.
	 *
	 * @var list<DetectorInterface>
	 */
	private readonly array $detectors;

	/**
	 * Use withDetectors().
	 *
	 * @param list<DetectorInterface> $detectors Ordered detectors.
	 * @param ScoreAggregator         $aggregator Aggregator.
	 * @param DecisionPolicy          $policy Policy.
	 */
	private function __construct(
		array $detectors,
		private readonly ScoreAggregator $aggregator,
		private readonly DecisionPolicy $policy
	) {
		$this->detectors = $detectors;
	}

	/**
	 * Builds a pipeline.
	 *
	 * @param iterable<DetectorInterface> $detectors Detectors, any order.
	 * @param DecisionPolicy|null         $policy Policy, defaults to production thresholds.
	 * @param ScoreAggregator|null        $aggregator Aggregator.
	 * @return self
	 */
	public static function withDetectors(
		iterable $detectors,
		?DecisionPolicy $policy = null,
		?ScoreAggregator $aggregator = null
	): self {
		$collected = array();

		foreach ( $detectors as $detector ) {
			$collected[ (string) $detector->key() ] = $detector;
		}

		\ksort( $collected );

		return new self(
			\array_values( $collected ),
			$aggregator ?? new ScoreAggregator(),
			$policy ?? DecisionPolicy::defaults()
		);
	}

	/**
	 * Scores one submission, stopping early once blocking is certain.
	 *
	 * @param Submission $submission Submission under test.
	 * @param Context    $context Ambient facts.
	 * @return Decision
	 */
	public function process( Submission $submission, Context $context ): Decision {
		$score = Score::zero();

		foreach ( $this->detectors as $detector ) {
			if ( ! $detector->supports( $submission->kind() ) ) {
				continue;
			}

			$score = $this->aggregator->add( $score, $detector->inspect( $submission, $context ) );

			if ( $score->isAtLeast( $this->policy->blockThreshold() ) ) {
				break;
			}
		}

		return $context->canModerate()
			? $this->policy->trusted( $this->policy->decide( $score ) )
			: $this->policy->decide( $score );
	}

	/**
	 * Detector keys in execution order.
	 *
	 * @return list<DetectorKey>
	 */
	public function detectorKeys(): array {
		$keys = array();

		foreach ( $this->detectors as $detector ) {
			$keys[] = $detector->key();
		}

		return $keys;
	}
}
