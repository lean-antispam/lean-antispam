<?php
/**
 * Gate "a claim in the docs is a feature in the code" (F1, ADR-070).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Pro\PlanTable;
use PHPUnit\Framework\TestCase;

/**
 * P0 removed the two features `PlanMatrix` sold but no code implemented. It was done by hand, which
 * means it can silently come back: the next paid row gets typed into `docs/PRICING.md` first and the
 * implementation is postponed. The assertions below make that a red gate instead of a refund.
 *
 * The source of truth for status is the status column of the pricing table (docs/PRICING.md): `✅` = shipped (code +
 * `Feature` case + a plan that sells it), `⬜`/`🟡` = promised but not built. Nothing here reads
 * `readme.txt`, because WordPress.org copy names benefits in prose, not by slug.
 */
final class ClaimsTest extends TestCase {

	/**
	 * Skips this suite when the add-on is not in the tree (ADR-116).
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		\AntiSpam\Tests\Support\AddonPresence::skipIfMissing( $this );
	}

	/**
	 * Status marker for a feature that exists.
	 */
	private const SHIPPED = '✅';

	/**
	 * Status markers for a feature that does not exist yet.
	 */
	private const PROMISED = array( '⬜', '🟡' );

	/**
	 * A `Feature` case is worth nothing if the pricing page never sells it.
	 *
	 * @return void
	 */
	public function test_every_feature_case_is_a_shipped_row(): void {
		$rows = $this->pricingRows();
		$bad  = array();

		foreach ( Feature::cases() as $feature ) {
			$status = $rows[ $feature->value ] ?? null;

			if ( null === $status ) {
				$bad[] = $feature->value . ' has a Feature case but no row in docs/PRICING.md';
				continue;
			}

			if ( self::SHIPPED !== $status ) {
				$bad[] = $feature->value . ' has a Feature case but the pricing page says "' . $status . '"';
			}
		}

		self::assertSame( array(), $bad, \implode( "\n", $bad ) );
	}

	/**
	 * A shipped row without a `Feature` case is the F1 bug: something sold that nothing gates.
	 *
	 * @return void
	 */
	public function test_every_shipped_row_has_a_feature_case(): void {
		$declared = \array_map( static fn( Feature $feature ): string => $feature->value, Feature::cases() );
		$bad      = array();

		foreach ( $this->pricingRows() as $slug => $status ) {
			if ( self::SHIPPED === $status && ! \in_array( $slug, $declared, true ) ) {
				$bad[] = $slug . ' is marked shipped but no Feature case exists';
			}
		}

		self::assertSame( array(), $bad, \implode( "\n", $bad ) );
	}

	/**
	 * The reverse of F1: a promise must not quietly become a `Feature` case before it has code.
	 *
	 * @return void
	 */
	public function test_promised_rows_have_no_feature_case(): void {
		$declared = \array_map( static fn( Feature $feature ): string => $feature->value, Feature::cases() );
		$bad      = array();

		foreach ( $this->pricingRows() as $slug => $status ) {
			$promised = \in_array( $status, self::PROMISED, true ) || \str_starts_with( $status, self::PROMISED[0] );

			if ( $promised && \in_array( $slug, $declared, true ) ) {
				$bad[] = $slug . ' is promised on the pricing page and already declared as a Feature case';
			}
		}

		self::assertSame( array(), $bad, \implode( "\n", $bad ) );
	}

	/**
	 * Every `Feature` case must be sold by a paid plan — a feature nobody sells is a matrix typo.
	 *
	 * @return void
	 */
	public function test_every_feature_case_is_sold_by_a_plan(): void {
		// Built from the add-on's own rows: the static registry is shared test state and another
		// suite may have reset it to the free-only edition before this test runs.
		$matrix = new PlanMatrix( PlanTable::rows() );
		$bad    = array();

		foreach ( Feature::cases() as $feature ) {
			if ( array() === $matrix->plansWith( $feature ) ) {
				$bad[] = $feature->value . ' is in Feature but no plan row sells it';
			}
		}

		self::assertSame( array(), $bad, \implode( "\n", $bad ) );
	}

	/**
	 * The summary table and the detail tables must agree, so one edit cannot leave them inconsistent.
	 *
	 * @return void
	 */
	public function test_detail_tables_agree_with_the_summary_table(): void {
		$conflicts = array();

		foreach ( $this->allPricingTables() as $slug => $statuses ) {
			if ( \count( \array_unique( $statuses ) ) > 1 ) {
				$conflicts[] = $slug . ' has conflicting statuses: ' . \implode( ' / ', \array_unique( $statuses ) );
			}
		}

		self::assertSame( array(), $conflicts, \implode( "\n", $conflicts ) );
	}

	/**
	 * The gate itself must keep reading rows; a parser that returns nothing would pass every test.
	 *
	 * @return void
	 */
	public function test_the_parser_actually_sees_the_pricing_table(): void {
		$rows = $this->pricingRows();

		self::assertArrayHasKey( 'custom_lists', $rows );
		self::assertArrayHasKey( 'geoip_country_rules', $rows );
		self::assertSame( self::SHIPPED, $rows['custom_lists'] );
		self::assertSame( '⬜', $rows['geoip_country_rules'] );
	}

	/**
	 * Slug => status, first occurrence wins (the summary table comes first in the file).
	 *
	 * @return array<string,string>
	 */
	private function pricingRows(): array {
		$first = array();

		foreach ( $this->allPricingTables() as $slug => $statuses ) {
			$first[ $slug ] = $statuses[0];
		}

		return $first;
	}

	/**
	 * Every pricing table row keyed by its feature slug. A slug only counts when the cell opens with a
	 * backticked `snake_case` word; rows that describe behaviour in prose are not features.
	 *
	 * @return array<string,list<string>>
	 */
	private function allPricingTables(): array {
		$lines  = \file( $this->pricingPath(), \FILE_IGNORE_NEW_LINES );
		$rows   = array();
		$column = null;

		if ( false === $lines ) {
			self::fail( 'Cannot read ' . $this->pricingPath() );
		}

		foreach ( $lines as $line ) {
			$line = \trim( $line );

			if ( ! \str_starts_with( $line, '|' ) ) {
				// A blank line or prose ends the current table.
				$column = null;
				continue;
			}

			$cells = \array_map( 'trim', \explode( '|', \trim( $line, '|' ) ) );

			$status_index = \array_search( 'Статус', $cells, true );

			if ( false !== $status_index ) {
				$column = $status_index;
				continue;
			}

			if ( null === $column || ! \array_key_exists( $column, $cells ) ) {
				continue;
			}

			$slug = $this->slugOf( $cells[0] );

			if ( null === $slug ) {
				continue;
			}

			$rows[ $slug ][] = $this->normalise( $cells[ $column ] );
		}

		return $rows;
	}

	/**
	 * Reduces a status cell to its marker: the cells carry prose and ADR numbers after the symbol.
	 *
	 * @param string $cell Status cell.
	 * @return string
	 */
	private function normalise( string $cell ): string {
		$cell = \trim( $cell );

		if ( \str_starts_with( $cell, self::SHIPPED ) ) {
			return self::SHIPPED;
		}

		foreach ( self::PROMISED as $marker ) {
			if ( \str_contains( $cell, $marker ) ) {
				return $marker;
			}
		}

		return $cell;
	}

	/**
	 * The slug a pricing row opens with, or null for a prose row.
	 *
	 * @param string $cell First cell of the row.
	 * @return string|null
	 */
	private function slugOf( string $cell ): ?string {
		if ( 1 === \preg_match( '/^`([a-z][a-z0-9_]{2,})`/', $cell, $matches ) ) {
			return $matches[1];
		}

		return null;
	}

	/**
	 * Absolute path of the pricing page.
	 *
	 * @return string
	 */
	private function pricingPath(): string {
		return \dirname( __DIR__, 2 ) . '/docs/PRICING.md';
	}
}
