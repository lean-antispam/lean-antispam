<?php
/**
 * Pipeline decorator that asks an optional reputation upstream about a submission the local
 * detectors already found suspicious (ADR-004, ADR-270).
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\ReputationRecord;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Submission;

/**
 * Lazy by construction: a submission the local detectors allowed or already blocked never
 * reaches the provider, so the remote call stays outside the critical path (ADR-004). A
 * decorator, not a detector — detectors only add weight, and this one has to change the action
 * when the upstream is down.
 */
final class ReputationPipeline implements PipelineInterface {

	/**
	 * Failure code the adapter returns when the site owner has not pasted a key.
	 *
	 * "Not configured" is not "the upstream is down": counting it as degradation would put a
	 * `provider_degraded` row in every free site's log every day.
	 */
	public const NOT_CONFIGURED = 'reputation.no_key';

	/**
	 * Codes that mean "this site has no upstream", not "the upstream is broken".
	 *
	 * @var list<string>
	 */
	private const BENIGN_FAILURES = array( self::NOT_CONFIGURED, 'reputation.disabled', 'reputation.not_configured' );

	/**
	 * Detector key the reputation signal reports under.
	 */
	private const KEY = 'reputation';

	/**
	 * Ceiling of the weight one remote signal may add, so confidence 100 cannot do the whole job.
	 */
	public const WEIGHT_CAP = 40;

	/**
	 * Builds the decorator.
	 *
	 * @param PipelineInterface           $inner Scoring pipeline.
	 * @param ReputationProviderInterface $provider Reputation provider port.
	 * @param DecisionPolicy              $policy Thresholds, dry run and the degraded action.
	 * @param FailMode                    $failMode What to do when the provider fails.
	 */
	public function __construct(
		private readonly PipelineInterface $inner,
		private readonly ReputationProviderInterface $provider,
		private readonly DecisionPolicy $policy = new DecisionPolicy( 70, 50, 35 ),
		private readonly FailMode $failMode = FailMode::FailOpen
	) {
	}

	/**
	 * Scores locally, then enriches only a review/challenge verdict.
	 *
	 * @param Submission $submission Submission under test.
	 * @param Context    $context Ambient facts.
	 * @return Decision
	 */
	public function process( Submission $submission, Context $context ): Decision {
		$decision = $this->inner->process( $submission, $context );
		$action   = $decision->action();

		// Allow means the local score never reached the review threshold — nothing a reputation
		// lookup could change. Block already short-circuited inside the scoring pipeline.
		if ( Action::Review !== $action && Action::Challenge !== $action ) {
			return $decision;
		}

		$ip = $submission->ip();

		if ( null === $ip ) {
			return $decision;
		}

		$result = $this->provider->lookup( $ip, $submission->email() );

		if ( $result->isErr() ) {
			return $this->failed( $decision, $result->failure()?->code() ?? '', $context );
		}

		$record = $result->unwrap();

		if ( ! $record->isSpam() ) {
			return $decision;
		}

		return $this->confirmed( $decision, $record, $context );
	}

	/**
	 * Detector keys are the inner pipeline's: this decorator adds a signal, not a detector.
	 *
	 * @return list<DetectorKey>
	 */
	public function detectorKeys(): array {
		return $this->inner->detectorKeys();
	}

	/**
	 * The upstream knows the subject: add the confidence as weight and re-apply the thresholds.
	 *
	 * @param Decision         $decision Decision from the local detectors.
	 * @param ReputationRecord $record Upstream verdict.
	 * @param Context          $context Ambient facts.
	 * @return Decision
	 */
	private function confirmed( Decision $decision, ReputationRecord $record, Context $context ): Decision {
		$detection = new Detection(
			DetectorKey::fromString( self::KEY ),
			\min( self::WEIGHT_CAP, $record->confidence() ),
			Reason::Reputation,
			array(
				'provider'   => $record->provider(),
				'confidence' => (string) $record->confidence(),
			)
		);

		return $this->trusted( $this->policy->decide( $decision->score()->add( $detection ) ), $context );
	}

	/**
	 * The upstream did not answer: the configured fail mode decides, and the log says why.
	 *
	 * @param Decision $decision Decision from the local detectors.
	 * @param string   $code Failure code.
	 * @param Context  $context Ambient facts.
	 * @return Decision
	 */
	private function failed( Decision $decision, string $code, Context $context ): Decision {
		if ( \in_array( $code, self::BENIGN_FAILURES, true ) ) {
			return $decision;
		}

		$score  = $decision->score()->note( Reason::ProviderDegraded );
		$action = $this->policy->degraded( $this->failMode );

		// Observing must not hold anything for review either: dry run keeps the wanted action on
		// the decision (ADR-098), exactly like the threshold mapping does.
		$degraded = $this->policy->isDryRun() && Action::Allow !== $action
			? new Decision( Action::Allow, $score, $action )
			: Decision::of( $action, $score );

		return $this->trusted( $degraded, $context );
	}

	/**
	 * A caller who may moderate the site is never held back by our own degradation (ADR-097).
	 *
	 * @param Decision $decision Decision to coerce.
	 * @param Context  $context Ambient facts.
	 * @return Decision
	 */
	private function trusted( Decision $decision, Context $context ): Decision {
		return $context->canModerate() ? $this->policy->trusted( $decision ) : $decision;
	}
}
