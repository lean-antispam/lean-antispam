<?php
/**
 * What the CLI may read from the decision log (ADR-099).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

/**
 * A narrow read port for `log` and `explain`: the command needs rows, one row by id, and the existing
 * aggregates — not the whole log API. Keeping it separate from the write side means a read-only
 * command cannot mutate anything by construction.
 */
interface DecisionLogReaderInterface {

	/**
	 * Newest rows first, inside a retention window.
	 *
	 * @param int $days Days to look back.
	 * @param int $limit Row cap.
	 * @return list<array<string,mixed>>
	 */
	public function recent( int $days = 30, int $limit = 5000 ): array;

	/**
	 * One row by primary key, or null when it does not exist.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function find( int $id ): ?array;

	/**
	 * Aggregates over a window.
	 *
	 * @param int $days Days to look back.
	 * @return array{actions:array<string,int>,reasons:array<string,int>,daily:array<string,mixed>}
	 */
	public function analytics( int $days = 30 ): array;
}
