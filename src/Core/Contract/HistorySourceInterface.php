<?php
/**
 * Port: paged, read-only access to history that predates the plugin (P7.3).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\HistorySlice;

/**
 * Three methods, deliberately (tests/Arch/InterfaceSizeTest): what can be scanned, one page of it,
 * and a rough total for the progress line.
 *
 * `page()` is a *key cursor*, not an offset — see `HistorySlice`. An implementation must return rows
 * in ascending identifier order and must not write anything: the scan is the one operation on this
 * plugin that reads a production table in bulk, and a source that mutates while it reads would make
 * every cursor wrong.
 */
interface HistorySourceInterface {

	/**
	 * Histories this platform offers right now.
	 *
	 * @return list<HistoryKind>
	 */
	public function kinds(): array;

	/**
	 * One page, optionally starting after a cursor.
	 *
	 * @param HistoryKind $kind Which history to read.
	 * @param int|null    $after Last identifier seen, null to start at the beginning.
	 * @param int         $limit Maximum rows.
	 * @return HistorySlice
	 */
	public function page( HistoryKind $kind, ?int $after, int $limit ): HistorySlice;

	/**
	 * Rough number of rows, for "scanned X of ~Y" — never exact, never a second full scan.
	 *
	 * @param HistoryKind $kind Which history to count.
	 * @return int
	 */
	public function estimate( HistoryKind $kind ): int;
}
