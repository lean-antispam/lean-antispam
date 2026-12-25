<?php
/**
 * Final answer for one submission.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Immutable pair of an action and the score that produced it.
 */
final class Decision {

	/**
	 * Builds a decision.
	 *
	 * @param Action      $action What to do.
	 * @param Score       $score Evidence behind the action.
	 * @param Action|null $would What the thresholds wanted, when dry run softened it (ADR-098).
	 */
	public function __construct(
		private readonly Action $action,
		private readonly Score $score,
		private readonly ?Action $would = null
	) {
	}

	/**
	 * Named constructor for readability at call sites.
	 *
	 * @param Action $action Action.
	 * @param Score  $score Score.
	 * @return self
	 */
	public static function of( Action $action, Score $score ): self {
		return new self( $action, $score );
	}

	/**
	 * What the platform must do.
	 *
	 * @return Action
	 */
	public function action(): Action {
		return $this->action;
	}

	/**
	 * The action the thresholds wanted when dry run downgraded it to `allow`, or null.
	 *
	 * Kept on the decision rather than recomputed: the log has to answer "what would have happened"
	 * long after the settings may have changed.
	 *
	 * @return Action|null
	 */
	public function would(): ?Action {
		return $this->would;
	}

	/**
	 * Evidence behind the action.
	 *
	 * @return Score
	 */
	public function score(): Score {
		return $this->score;
	}

	/**
	 * Reason codes of the contributing detections.
	 *
	 * @return list<Reason>
	 */
	public function reasons(): array {
		return $this->score->reasons();
	}

	/**
	 * Whether the submission must not be persisted.
	 *
	 * @return bool
	 */
	public function isBlocking(): bool {
		return $this->action->isBlocking();
	}

	/**
	 * Log-safe single line: action, score and reason codes (no PII).
	 *
	 * @return string
	 */
	public function describe(): string {
		$reasons = \array_map(
			static fn ( Reason $reason ): string => $reason->value,
			$this->reasons()
		);

		return \sprintf(
			'action=%s%s score=%d reasons=%s',
			$this->action->value,
			null === $this->would ? '' : ' would=' . $this->would->value,
			$this->score->value(),
			array() === $reasons ? '-' : \implode( ',', $reasons )
		);
	}
}
