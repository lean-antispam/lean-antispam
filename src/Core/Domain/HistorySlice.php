<?php
/**
 * One page of history, plus the cursor that fetches the next one.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * The cursor is the last primary key seen, not an offset. Reason (P7.3): the scan is followed by
 * deletions of the very rows it walked, and `OFFSET n` after deleting n rows skips n unseen rows —
 * https://use-the-index-luke.com/no-offset. A key cursor stays correct no matter what is removed
 * behind it, and it is a primary-key range instead of a filesort.
 */
final class HistorySlice {

	/**
	 * Builds a slice.
	 *
	 * @param list<Submission> $rows Rows in ascending primary-key order.
	 * @param int|null         $nextAfter Last key seen, or null when the slice is the last one.
	 */
	public function __construct(
		private readonly array $rows,
		private readonly ?int $nextAfter
	) {
	}

	/**
	 * An empty slice: nothing left to scan.
	 *
	 * @return self
	 */
	public static function empty(): self {
		return new self( array(), null );
	}

	/**
	 * Rows, ascending by primary key.
	 *
	 * @return list<Submission>
	 */
	public function rows(): array {
		return $this->rows;
	}

	/**
	 * Cursor for the next request, null when this slice was empty.
	 *
	 * @return int|null
	 */
	public function nextAfter(): ?int {
		return $this->nextAfter;
	}

	/**
	 * Whether the source has nothing (more) to give.
	 *
	 * @return bool
	 */
	public function isEmpty(): bool {
		return array() === $this->rows;
	}
}
