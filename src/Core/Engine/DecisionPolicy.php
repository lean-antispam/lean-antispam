<?php
/**
 * Turns a score into an action.
 *
 * @package AntiSpam\Core\Engine
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Engine;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use InvalidArgumentException;

/**
 * Thresholds come from settings; ordering is validated once here so scoring cannot be
 * accidentally configured to block everything.
 */
final class DecisionPolicy {

	/**
	 * Builds a policy.
	 *
	 * @param int  $block Block threshold, 0..100.
	 * @param int  $review Review threshold, 0..100.
	 * @param int  $challenge Challenge threshold, 0..100.
	 * @param bool $dryRun Observe only: downgrade every non-allow action, keeping what was wanted
	 *                     (ADR-098). Off by default — a fresh install must protect, not watch.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		private readonly int $block,
		private readonly int $review,
		private readonly int $challenge,
		private readonly bool $dryRun = false
	) {
		$withinRange = $block <= Score::MAX && $review <= Score::MAX && $challenge <= Score::MAX;
		$ordered     = 0 <= $challenge && $challenge <= $review && $review <= $block;

		if ( ! $withinRange || ! $ordered ) {
			throw new InvalidArgumentException( 'Thresholds must satisfy 0 <= challenge <= review <= block <= 100.' );
		}
	}

	/**
	 * Production defaults: block ≥70, review ≥50, challenge ≥35.
	 *
	 * @return self
	 */
	public static function defaults(): self {
		return new self( 70, 50, 35 );
	}

	/**
	 * Maps a score onto an action, honouring dry run.
	 *
	 * @param Score $score Score.
	 * @return Decision
	 */
	public function decide( Score $score ): Decision {
		$action = $this->actionFor( $score->value() );

		if ( $this->dryRun && Action::Allow !== $action ) {
			// The evidence stays, the action does not: what the thresholds wanted is carried on the
			// decision so the log can answer "what would have happened" later (ADR-098).
			return new Decision( Action::Allow, $score, $action );
		}

		return Decision::of( $action, $score );
	}

	/**
	 * Thresholds in force, keyed the way `Support\Explanation` expects them.
	 *
	 * @return array{challenge:int,review:int,block:int}
	 */
	public function thresholds(): array {
		return array(
			'challenge' => $this->challenge,
			'review'    => $this->review,
			'block'     => $this->block,
		);
	}

	/**
	 * Whether the site is observing instead of acting.
	 *
	 * @return bool
	 */
	public function isDryRun(): bool {
		return $this->dryRun;
	}

	/**
	 * Plain threshold mapping, before dry run and before trust.
	 *
	 * @param int $value Score, 0..100.
	 * @return Action
	 */
	private function actionFor( int $value ): Action {
		if ( $value >= $this->block ) {
			return Action::Block;
		}

		if ( $value >= $this->review ) {
			return Action::Review;
		}

		if ( $value >= $this->challenge ) {
			return Action::Challenge;
		}

		return Action::Allow;
	}

	/**
	 * Coerces a decision for a caller who may moderate the site (ADR-097).
	 *
	 * Evidence is kept — score and reasons stay in the log — but the action becomes `allow` and the
	 * score gains the `trusted_user` note, so the journal answers "why was this not blocked" instead
	 * of hiding it. Nothing changes when the score already allowed the submission.
	 *
	 * @param Decision $decision Decision from the plain thresholds.
	 * @return Decision
	 */
	public function trusted( Decision $decision ): Decision {
		// Trust beats observation: a moderator's own submission was never "would have been blocked",
		// so the dry-run intent is dropped rather than reported (ADR-097 + ADR-098).
		if ( Action::Allow === $decision->action() && null === $decision->would() ) {
			return $decision;
		}

		return Decision::of( Action::Allow, $decision->score()->note( Reason::TrustedUser ) );
	}

	/**
	 * Block threshold, used by the pipeline to short-circuit.
	 *
	 * @return int
	 */
	public function blockThreshold(): int {
		return $this->block;
	}

	/**
	 * Action for an unscoreable submission under the configured fail mode (ADR-010).
	 *
	 * @param FailMode $mode Degradation policy.
	 * @return Action
	 */
	public function degraded( FailMode $mode ): Action {
		return $mode->degradedAction();
	}
}
