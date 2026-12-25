<?php
/**
 * What one decision was made of — the answer to "why was this blocked?" (ADR-098, P7.1).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;

/**
 * Immutable view over one decision: the contributions, the score, the thresholds and what would have
 * had to change for a different answer.
 *
 * Deliberately port-agnostic and free of formatting: a screen, a CLI command and an export all need
 * the same facts in a different shape, and none of them should re-derive the arithmetic (that is how
 * two explanations of one decision start disagreeing).
 */
final class Explanation {

	/**
	 * Builds an explanation.
	 *
	 * @param Decision                                  $decision Decision under explanation.
	 * @param array{challenge:int,review:int,block:int} $thresholds Thresholds in force.
	 */
	public function __construct(
		private readonly Decision $decision,
		private readonly array $thresholds
	) {
	}

	/**
	 * Contributions, strongest first, as plain arrays so any adapter can render them.
	 *
	 * @return list<array{key:string,weight:int,reason:string}>
	 */
	public function components(): array {
		return \array_map(
			static fn ( Detection $detection ): array => array(
				'key'    => (string) $detection->key(),
				'weight' => $detection->weight(),
				'reason' => $detection->reason()->value,
			),
			$this->decision->score()->components()
		);
	}

	/**
	 * Total score, capped the same way the aggregate caps it.
	 *
	 * @return int
	 */
	public function total(): int {
		return $this->decision->score()->value();
	}

	/**
	 * The action that was taken.
	 *
	 * @return Action
	 */
	public function action(): Action {
		return $this->decision->action();
	}

	/**
	 * The action the thresholds wanted when dry run softened the answer, or null.
	 *
	 * @return Action|null
	 */
	public function would(): ?Action {
		return $this->decision->would();
	}

	/**
	 * Thresholds in force when the decision was made.
	 *
	 * @return array{challenge:int,review:int,block:int}
	 */
	public function thresholds(): array {
		return $this->thresholds;
	}

	/**
	 * Threshold value for one action, or null for `allow` (which has none).
	 *
	 * @param Action $action Action.
	 * @return int|null
	 */
	public function thresholdFor( Action $action ): ?int {
		return match ( $action ) {
			Action::Challenge => $this->thresholds['challenge'],
			Action::Review    => $this->thresholds['review'],
			Action::Block     => $this->thresholds['block'],
			Action::Allow     => null,
		};
	}

	/**
	 * Points that separated this submission from an action: negative = how many were missing.
	 *
	 * `distanceTo( Action::Block )` on a score of 62 with a block threshold of 70 returns -8, which
	 * reads as "eight points short". Returns null for `allow`, which has no threshold.
	 *
	 * @param Action $target Action to compare against.
	 * @return int|null
	 */
	public function distanceTo( Action $target ): ?int {
		$threshold = $this->thresholdFor( $target );

		return null === $threshold ? null : $this->total() - $threshold;
	}

	/**
	 * One machine-readable line for logs and CLI output; no PII, no formatting.
	 *
	 * @return string
	 */
	public function describe(): string {
		$parts = array();

		foreach ( $this->components() as $component ) {
			$parts[] = $component['key'] . ':' . $component['weight'];
		}

		return \sprintf(
			'action=%s%s score=%d of block=%d review=%d challenge=%d [%s]',
			$this->action()->value,
			null === $this->would() ? '' : ' would=' . $this->would()->value,
			$this->total(),
			$this->thresholds['block'],
			$this->thresholds['review'],
			$this->thresholds['challenge'],
			array() === $parts ? '-' : \implode( ',', $parts )
		);
	}
}
