<?php
/**
 * What one scan step produced.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Bounded on purpose: a batch is what fits in one request (100 rows by default), so the caller can
 * persist it, show progress and come back. The batch never grows with the site.
 */
final class ScanBatch {

	/**
	 * Builds a batch.
	 *
	 * @param HistoryKind         $kind Which history was scanned.
	 * @param list<ScanCandidate> $candidates One candidate per row actually read.
	 * @param int|null            $nextAfter Cursor for the next step, null when the source is exhausted.
	 */
	public function __construct(
		private readonly HistoryKind $kind,
		private readonly array $candidates,
		private readonly ?int $nextAfter
	) {
	}

	/**
	 * Which history was scanned.
	 *
	 * @return HistoryKind
	 */
	public function kind(): HistoryKind {
		return $this->kind;
	}

	/**
	 * One candidate per row read, in ascending primary-key order.
	 *
	 * @return list<ScanCandidate>
	 */
	public function candidates(): array {
		return $this->candidates;
	}

	/**
	 * Cursor for the next step, null when there is nothing left.
	 *
	 * @return int|null
	 */
	public function nextAfter(): ?int {
		return $this->nextAfter;
	}

	/**
	 * How many rows this step read.
	 *
	 * @return int
	 */
	public function scanned(): int {
		return \count( $this->candidates );
	}

	/**
	 * Whether the source is exhausted (last step).
	 *
	 * @return bool
	 */
	public function isLast(): bool {
		return null === $this->nextAfter;
	}

	/**
	 * The rows a paid cleanup may act on: `block` only (P7.3).
	 *
	 * @return list<ScanCandidate>
	 */
	public function blocking(): array {
		return \array_values( \array_filter( $this->candidates, static fn ( ScanCandidate $candidate ): bool => $candidate->isBlocking() ) );
	}

	/**
	 * How many rows fall into each action, e.g. `array( 'block' => 3, 'allow' => 97 )`.
	 *
	 * @return array<string,int>
	 */
	public function counts(): array {
		$counts = array();

		foreach ( $this->candidates as $candidate ) {
			$key            = $candidate->action()->value;
			$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + 1;
		}

		return $counts;
	}
}
