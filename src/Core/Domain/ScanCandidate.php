<?php
/**
 * One history row the scan has an opinion about.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * A candidate is a decision plus the identity of the row it was made about — nothing else, because
 * the review screen has to show *reasons* and the applier has to know *which object*. The comment
 * text, the author address and the IP stay out of this object: they are read once, scored, and
 * dropped (ADR-009).
 */
final class ScanCandidate {

	/**
	 * Builds a candidate.
	 *
	 * @param int         $objectId Platform identifier of the row (comment ID, user ID, order ID).
	 * @param HistoryKind $kind Which history it came from.
	 * @param Decision    $decision What the engine decided about it.
	 */
	public function __construct(
		private readonly int $objectId,
		private readonly HistoryKind $kind,
		private readonly Decision $decision
	) {
	}

	/**
	 * Platform identifier of the scanned row.
	 *
	 * @return int
	 */
	public function objectId(): int {
		return $this->objectId;
	}

	/**
	 * Which history the row came from.
	 *
	 * @return HistoryKind
	 */
	public function kind(): HistoryKind {
		return $this->kind;
	}

	/**
	 * The engine's decision, including the dry-run `would` (ADR-098).
	 *
	 * @return Decision
	 */
	public function decision(): Decision {
		return $this->decision;
	}

	/**
	 * What the site would do with this row.
	 *
	 * @return Action
	 */
	public function action(): Action {
		return $this->decision->action();
	}

	/**
	 * Risk score of the row.
	 *
	 * @return int
	 */
	public function score(): int {
		return $this->decision->score()->value();
	}

	/**
	 * Reason codes behind the score, in order of strength.
	 *
	 * @return list<Reason>
	 */
	public function reasons(): array {
		return $this->decision->score()->reasons();
	}

	/**
	 * Whether the row is eligible for a cleanup action at all — only `block` rows are (P7.3).
	 *
	 * @return bool
	 */
	public function isBlocking(): bool {
		return Action::Block === $this->action();
	}
}
