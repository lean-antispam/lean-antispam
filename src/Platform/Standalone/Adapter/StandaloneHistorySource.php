<?php
/**
 * Standalone hosts ship no history: the host injects its own source (P7.3).
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\HistorySlice;

/**
 * A SaaS host keeps its history in its own database and passes a real source into the container, the
 * same way it passes a dataset provider. This adapter exists so the port has an owner on every
 * platform (tests/Arch/ContractImplementationTest) and so `scan()` has an honest answer — "nothing to
 * scan" — instead of a fatal error on a host that never wired one.
 */
final class StandaloneHistorySource implements HistorySourceInterface {

	/**
	 * Nothing to scan.
	 *
	 * @return list<HistoryKind>
	 */
	public function kinds(): array {
		return array();
	}

	/**
	 * Nothing to scan.
	 *
	 * @param HistoryKind $kind Which history.
	 * @param int|null    $after Cursor.
	 * @param int         $limit Rows.
	 * @return HistorySlice
	 */
	public function page( HistoryKind $kind, ?int $after, int $limit ): HistorySlice {
		return HistorySlice::empty();
	}

	/**
	 * Nothing to scan.
	 *
	 * @param HistoryKind $kind Which history.
	 * @return int
	 */
	public function estimate( HistoryKind $kind ): int {
		return 0;
	}
}
