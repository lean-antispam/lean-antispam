<?php
/**
 * Test double: a decision log with fixed rows (ADR-099).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Platform\WordPress\Cli\DecisionLogReaderInterface;

/**
 * No database, no SQL: the command's job is filtering, shaping and exit codes, and those are testable
 * against three rows as well as against three thousand.
 */
final class FixedDecisionLogReader implements DecisionLogReaderInterface {

	/**
	 * Calls made to `recent()`: [days, limit].
	 *
	 * @var list<array{int,int}>
	 */
	public array $recentCalls = array();

	/**
	 * Builds the double.
	 *
	 * @param list<array<string,mixed>>                                                            $rows Rows `recent()` returns.
	 * @param array<array-key,array<string,mixed>>                                                 $byId Rows `find()` answers, keyed by id.
	 * @param array{actions:array<string,int>,reasons:array<string,int>,daily:array<string,mixed>} $analytics Aggregates.
	 */
	public function __construct(
		private readonly array $rows = array(),
		private readonly array $byId = array(),
		private readonly array $analytics = array(
			'actions' => array(),
			'reasons' => array(),
			'daily'   => array(),
		)
	) {
	}

	/**
	 * The fixed rows.
	 *
	 * @param int $days Days.
	 * @param int $limit Limit.
	 * @return list<array<string,mixed>>
	 */
	public function recent( int $days = 30, int $limit = 5000 ): array {
		$this->recentCalls[] = array( $days, $limit );

		return $this->rows;
	}

	/**
	 * One fixed row.
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function find( int $id ): ?array {
		return $this->byId[ $id ] ?? null;
	}

	/**
	 * Fixed aggregates.
	 *
	 * @param int $days Days.
	 * @return array{actions:array<string,int>,reasons:array<string,int>,daily:array<string,mixed>}
	 */
	public function analytics( int $days = 30 ): array {
		return $this->analytics;
	}
}
