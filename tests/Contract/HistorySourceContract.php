<?php
/**
 * Contract every HistorySource implementation must satisfy (P7.3).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * Four properties, and every one of them is a bug when broken:
 *
 * 1. the source says which histories it can read;
 * 2. a page is ascending by identifier and no larger than asked;
 * 3. the cursor never repeats a row and always moves forward — this is what makes deletion behind the
 *    cursor safe, and the reason `page()` takes an identifier rather than an offset;
 * 4. the end is reported as an empty page with a null cursor, so callers can stop without guessing.
 */
abstract class HistorySourceContract extends WordPressTestCase {

	/**
	 * Source under test, built fresh on every call.
	 *
	 * @return HistorySourceInterface
	 */
	abstract protected function source(): HistorySourceInterface;

	/**
	 * History kind the source is guaranteed to have rows for.
	 *
	 * @return HistoryKind
	 */
	abstract protected function kind(): HistoryKind;

	/**
	 * The source announces the kind it can read.
	 *
	 * @return void
	 */
	public function test_the_kind_is_announced(): void {
		self::assertContains( $this->kind(), $this->source()->kinds() );
	}

	/**
	 * A page is ordered and never longer than the limit.
	 *
	 * @return void
	 */
	public function test_a_page_is_ordered_and_bounded(): void {
		$page = $this->source()->page( $this->kind(), null, 2 );
		$ids  = $this->ids( $page->rows() );

		self::assertLessThanOrEqual( 2, \count( $ids ), 'page() returned more rows than asked for' );

		$sorted = $ids;
		\sort( $sorted );

		self::assertSame( $sorted, $ids, 'rows must be ascending by identifier' );
	}

	/**
	 * The cursor moves forward and never repeats a row.
	 *
	 * @return void
	 */
	public function test_the_cursor_moves_forward_without_repeating_rows(): void {
		$first = $this->source()->page( $this->kind(), null, 2 );

		if ( null === $first->nextAfter() ) {
			self::markTestSkipped( 'the source has fewer rows than one page' );
		}

		$second = $this->source()->page( $this->kind(), $first->nextAfter(), 2 );

		$firstIds  = $this->ids( $first->rows() );
		$secondIds = $this->ids( $second->rows() );

		self::assertSame( array(), \array_intersect( $firstIds, $secondIds ), 'the second page repeated a row' );

		if ( array() !== $secondIds ) {
			self::assertGreaterThan( \max( $firstIds ), \min( $secondIds ), 'the cursor did not move forward' );
		}
	}

	/**
	 * Past the last row, the source says so instead of looping.
	 *
	 * @return void
	 */
	public function test_the_end_of_the_history_is_reported(): void {
		$page = $this->source()->page( $this->kind(), 999999999, 10 );

		self::assertSame( array(), $page->rows() );
		self::assertNull( $page->nextAfter() );
	}

	/**
	 * The estimate is a number, not a second full scan of the table.
	 *
	 * @return void
	 */
	public function test_the_estimate_is_not_negative(): void {
		self::assertGreaterThanOrEqual( 0, $this->source()->estimate( $this->kind() ) );
	}

	/**
	 * Identifiers of a page.
	 *
	 * @param array<int,mixed> $rows Rows.
	 * @return list<int>
	 */
	private function ids( array $rows ): array {
		$ids = array();

		foreach ( $rows as $row ) {
			$ids[] = (int) $row->id()->value();
		}

		return $ids;
	}
}
