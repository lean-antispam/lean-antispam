<?php
/**
 * Paged history out of a plain array, for the tests that must not need a database.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\HistorySlice;
use AntiSpam\Core\Domain\Submission;

/**
 * Behaves like the platform sources: ascending identifiers, strict `id > cursor`, and a null cursor
 * on the last page — the three properties the scanner depends on.
 */
final class InMemoryHistorySource implements HistorySourceInterface {

	/**
	 * Rows per kind.
	 *
	 * @var array<string,list<Submission>>
	 */
	private readonly array $rows;

	/**
	 * Builds the source.
	 *
	 * @param array<string,list<Submission>> $rows Kind value => rows, ascending by identifier.
	 */
	public function __construct( array $rows ) {
		$this->rows = $rows;
	}

	/**
	 * Kinds that have rows.
	 *
	 * @return list<HistoryKind>
	 */
	public function kinds(): array {
		$kinds = array();

		foreach ( \array_keys( $this->rows ) as $value ) {
			$kind = HistoryKind::tryFrom( $value );

			if ( null !== $kind ) {
				$kinds[] = $kind;
			}
		}

		return $kinds;
	}

	/**
	 * One page.
	 *
	 * @param HistoryKind $kind Which history.
	 * @param int|null    $after Last identifier seen.
	 * @param int         $limit Rows.
	 * @return HistorySlice
	 */
	public function page( HistoryKind $kind, ?int $after, int $limit ): HistorySlice {
		$limit = \max( 1, $limit );
		$after = \max( 0, (int) $after );
		$rows  = array();
		$last  = null;

		foreach ( $this->rows[ $kind->value ] ?? array() as $row ) {
			$id = (int) $row->id()->value();

			if ( $id <= $after ) {
				continue;
			}

			if ( \count( $rows ) >= $limit ) {
				return new HistorySlice( $rows, $last );
			}

			$rows[] = $row;
			$last   = $id;
		}

		return new HistorySlice( $rows, null );
	}

	/**
	 * Rows of one kind.
	 *
	 * @param HistoryKind $kind Which history.
	 * @return int
	 */
	public function estimate( HistoryKind $kind ): int {
		return \count( $this->rows[ $kind->value ] ?? array() );
	}
}
