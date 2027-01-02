<?php
/**
 * Accumulated suspicion with its contributing detections.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Immutable: `add()` returns a new instance, so a score can be passed around freely.
 */
final class Score {

	/**
	 * Hard ceiling of the scoring scale.
	 */
	public const MAX = 100;

	/**
	 * Contributing detections, one per detector key.
	 *
	 * @var array<string,Detection>
	 */
	private readonly array $components;

	/**
	 * Reasons that are not a detection: things the pipeline did *because of the caller* rather than
	 * because of evidence (ADR-097, `trusted_user`). They never add weight — a note explains a
	 * decision, it does not make one.
	 *
	 * @var list<Reason>
	 */
	private readonly array $notes;

	/**
	 * Use zero()/add().
	 *
	 * @param array<string,Detection> $components Contributing detections.
	 * @param list<Reason>            $notes Reasons without weight.
	 */
	private function __construct( array $components, array $notes = array() ) {
		$this->components = $components;
		$this->notes      = $notes;
	}

	/**
	 * Score with no signals.
	 *
	 * @return self
	 */
	public static function zero(): self {
		return new self( array() );
	}

	/**
	 * Adds a detection, keeping the strongest one per detector key (idempotent).
	 *
	 * @param Detection $detection Detection.
	 * @return self
	 */
	public function add( Detection $detection ): self {
		$key      = (string) $detection->key();
		$existing = $this->components[ $key ] ?? null;

		if ( ! $detection->isSignal() ) {
			return $this;
		}

		if ( null !== $existing && $existing->weight() >= $detection->weight() ) {
			return $this;
		}

		$components         = $this->components;
		$components[ $key ] = $detection;

		return new self( $components, $this->notes );
	}

	/**
	 * Records a reason that carries no weight — an explanation, not evidence.
	 *
	 * @param Reason $reason Reason code.
	 * @return self
	 */
	public function note( Reason $reason ): self {
		if ( \in_array( $reason, $this->notes, true ) ) {
			return $this;
		}

		$notes   = $this->notes;
		$notes[] = $reason;

		return new self( $this->components, $notes );
	}

	/**
	 * Monotonically non-decreasing total, capped at MAX.
	 *
	 * @return int
	 */
	public function value(): int {
		$total = 0;

		foreach ( $this->components as $detection ) {
			$total += $detection->weight();
		}

		return \min( self::MAX, $total );
	}

	/**
	 * Contributing detections, strongest first.
	 *
	 * @return list<Detection>
	 */
	public function components(): array {
		$components = \array_values( $this->components );
		\usort(
			$components,
			static fn ( Detection $left, Detection $right ): int => $right->weight() <=> $left->weight()
		);

		return $components;
	}

	/**
	 * Unique reasons of all contributing detections, in order of strength.
	 *
	 * @return list<Reason>
	 */
	public function reasons(): array {
		$reasons = array();

		foreach ( $this->components() as $detection ) {
			if ( ! \in_array( $detection->reason(), $reasons, true ) ) {
				$reasons[] = $detection->reason();
			}
		}

		foreach ( $this->notes as $note ) {
			if ( ! \in_array( $note, $reasons, true ) ) {
				$reasons[] = $note;
			}
		}

		return $reasons;
	}

	/**
	 * Threshold comparison helper.
	 *
	 * @param int $threshold Threshold 0..100.
	 * @return bool
	 */
	public function isAtLeast( int $threshold ): bool {
		return $this->value() >= $threshold;
	}
}
