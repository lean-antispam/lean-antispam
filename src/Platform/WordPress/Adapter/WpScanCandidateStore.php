<?php
/**
 * Stores and reads scan candidates (P7.3).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table name; every value is bound.

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\ScanBatch;
use AntiSpam\Core\Domain\ScanCandidate;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use Psr\Clock\ClockInterface;

/**
 * The free half of P7.3, and the reason the paid half is cheap: the scan pays for itself once, and
 * every later pass reads this table instead of `wp_comments`.
 *
 * Nothing personal is written — `object_id`, `score`, reason codes, state, actor. The reasons are
 * stored as `code:weight` pairs (the shape `detectors` already uses in the log), so the review screen
 * can explain a row without a single join back to the comment body.
 */
final class WpScanCandidateStore {

	/**
	 * Waiting for an admin decision.
	 */
	public const STATE_PENDING = 'pending';

	/**
	 * Already acted on.
	 */
	public const STATE_APPLIED = 'applied';

	/**
	 * The platform refused the action (comment already deleted elsewhere, insufficient capability).
	 */
	public const STATE_FAILED = 'failed';

	/**
	 * Rows the review screen shows per page.
	 */
	public const PER_PAGE = 100;

	/**
	 * Builds the store.
	 *
	 * @param ClockInterface $clock Time source, injected so tests are deterministic.
	 */
	public function __construct(
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Persists one batch of candidates.
	 *
	 * @param string    $scanId Scan identifier.
	 * @param ScanBatch $batch Candidates to keep.
	 * @return int Rows written.
	 */
	public function store( string $scanId, ScanBatch $batch ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'insert' ) ) {
			return 0;
		}

		$table   = MigrationRunner::table( 'scan_candidates' );
		$written = 0;
		$now     = $this->clock->now()->format( 'Y-m-d H:i:s' );

		foreach ( $batch->candidates() as $candidate ) {
			$inserted = $wpdb->insert(
				$table,
				array(
					'scan_id'      => $scanId,
					'kind'         => $candidate->kind()->value,
					'object_id'    => $candidate->objectId(),
					'score'        => $candidate->score(),
					'action'       => $candidate->action()->value,
					'would_action' => $candidate->decision()->would()?->value ?? '',
					'reasons'      => self::encodeReasons( $candidate ),
					'state'        => self::STATE_PENDING,
					'scanned_at'   => $now,
				),
				array( '%s', '%s', '%d', '%d', '%s', '%s', '%s', '%s', '%s' )
			);

			if ( false !== $inserted && $inserted > 0 ) {
				++$written;
			}
		}

		return $written;
	}

	/**
	 * One page of a scan's cleanup queue: `block` rows still `pending`, lowest identifier first.
	 *
	 * The same predicate `pending()` walks, because the screen is the queue — a row the cleanup can
	 * never act on (`allow`, already `applied` or `failed`) must not sit in the list forever: the
	 * scan read it, the progress line counted it, and there is nothing left to do about it.
	 *
	 * @param string $scanId Scan identifier.
	 * @param int    $limit Rows to return.
	 * @param int    $offset Rows to skip.
	 * @return list<array<string,mixed>> Rows as associative arrays.
	 */
	public function rows( string $scanId, int $limit = self::PER_PAGE, int $offset = 0 ): array {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_results' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return array();
		}

		$table = MigrationRunner::table( 'scan_candidates' );
		$sql   = 'SELECT object_id, kind, score, action, would_action, reasons, state FROM ' . $table
			. ' WHERE scan_id = %s AND state = %s AND action = %s ORDER BY object_id ASC LIMIT %d OFFSET %d';

		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $scanId, self::STATE_PENDING, Action::Block->value, \max( 1, $limit ), \max( 0, $offset ) ),
			\ARRAY_A
		);

		return \is_array( $rows ) ? \array_values( $rows ) : array();
	}

	/**
	 * How the current scan is doing, for the progress line.
	 *
	 * @param string $scanId Scan identifier.
	 * @return array{total:int,actions:array<string,int>,states:array<string,int>,actionable:int}
	 */
	public function summary( string $scanId ): array {
		global $wpdb;

		$summary = array(
			'total'      => 0,
			'actions'    => array(),
			'states'     => array(),
			'actionable' => 0,
		);

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_results' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return $summary;
		}

		$table = MigrationRunner::table( 'scan_candidates' );
		$sql   = 'SELECT action, state, COUNT(*) AS total FROM ' . $table . ' WHERE scan_id = %s GROUP BY action, state';

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $scanId ), \ARRAY_A );

		foreach ( (array) $rows as $row ) {
			$total  = (int) ( $row['total'] ?? 0 );
			$action = (string) ( $row['action'] ?? '' );
			$state  = (string) ( $row['state'] ?? '' );

			$summary['total']             += $total;
			$summary['actions'][ $action ] = ( $summary['actions'][ $action ] ?? 0 ) + $total;
			$summary['states'][ $state ]   = ( $summary['states'][ $state ] ?? 0 ) + $total;

			if ( self::STATE_PENDING === $state && Action::Block->value === $action ) {
				$summary['actionable'] += $total;
			}
		}

		return $summary;
	}

	/**
	 * Candidates a cleanup may act on: `block` rows still waiting, lowest identifier first.
	 *
	 * The applier walks *this* list, never `wp_comments`: the scan already paid for the scoring, and
	 * deleting rows from the table it pages over would make every later page wrong (ADR-100).
	 *
	 * @param string $scanId Scan identifier.
	 * @param int    $limit Rows this batch.
	 * @return list<array{object_id:int,kind:string}>
	 */
	public function pending( string $scanId, int $limit = self::PER_PAGE ): array {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_results' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return array();
		}

		$table = MigrationRunner::table( 'scan_candidates' );
		$sql   = 'SELECT object_id, kind FROM ' . $table
			. ' WHERE scan_id = %s AND state = %s AND action = %s ORDER BY object_id ASC LIMIT %d';

		$rows = $wpdb->get_results(
			$wpdb->prepare( $sql, $scanId, self::STATE_PENDING, Action::Block->value, \max( 1, $limit ) ),
			\ARRAY_A
		);

		$out = array();

		foreach ( (array) $rows as $row ) {
			$id = (int) ( $row['object_id'] ?? 0 );

			if ( $id > 0 ) {
				$out[] = array(
					'object_id' => $id,
					'kind'      => (string) ( $row['kind'] ?? '' ),
				);
			}
		}

		return $out;
	}

	/**
	 * Records the outcome of one applied batch: who did it, when, and whether it worked.
	 *
	 * Idempotence lives in the `state = 'pending'` predicate: a double submit (two tabs, a reloaded
	 * POST) cannot act on the same comment twice, because the second update matches nothing.
	 *
	 * @param string    $scanId Scan identifier.
	 * @param list<int> $objectIds Rows acted on.
	 * @param int       $userId Who pressed the button.
	 * @param string    $state New state, `applied` or `failed`.
	 * @return int Rows changed.
	 */
	public function markApplied( string $scanId, array $objectIds, int $userId, string $state = self::STATE_APPLIED ): int {
		global $wpdb;

		if ( array() === $objectIds || ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table        = MigrationRunner::table( 'scan_candidates' );
		$ids          = \array_values( \array_filter( \array_map( 'intval', $objectIds ), static fn ( int $id ): bool => $id > 0 ) );
		$placeholders = \implode( ',', \array_fill( 0, \count( $ids ), '%d' ) );

		if ( '' === $placeholders ) {
			return 0;
		}

		$sql = 'UPDATE ' . $table . ' SET state = %s, applied_by = %d, applied_at = %s'
			. ' WHERE scan_id = %s AND state = %s AND object_id IN (' . $placeholders . ')';

		$args = \array_merge(
			array( $state, $userId, $this->clock->now()->format( 'Y-m-d H:i:s' ), $scanId, self::STATE_PENDING ),
			$ids
		);

		$changed = $wpdb->query( $wpdb->prepare( $sql, $args ) );

		return \is_int( $changed ) ? $changed : 0;
	}

	/**
	 * Drops the candidates of one scan — the "Start over" button clears the review list with this.
	 *
	 * @param string $scanId Scan identifier; empty string matches nothing and removes nothing.
	 * @return int Rows removed.
	 */
	public function forget( string $scanId ): int {
		global $wpdb;

		if ( '' === $scanId || ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table   = MigrationRunner::table( 'scan_candidates' );
		$removed = $wpdb->query( $wpdb->prepare( 'DELETE FROM ' . $table . ' WHERE scan_id = %s', $scanId ) );

		return \is_int( $removed ) ? $removed : 0;
	}

	/**
	 * Drops candidates older than the retention window — the same cron that purges the log calls this.
	 *
	 * @param int $days Window in days.
	 * @return int Rows removed.
	 */
	public function purgeOlderThan( int $days ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table  = MigrationRunner::table( 'scan_candidates' );
		$cutoff = $this->clock->now()->modify( '-' . \max( 1, $days ) . ' days' )->format( 'Y-m-d H:i:s' );
		$sql    = 'DELETE FROM ' . $table . ' WHERE scanned_at < %s';

		$removed = $wpdb->query( $wpdb->prepare( $sql, $cutoff ) );

		return \is_int( $removed ) ? $removed : 0;
	}

	/**
	 * Forgets candidates that point at erased personal data.
	 *
	 * @param string    $kind History kind (`comment`, `user`).
	 * @param list<int> $objectIds Platform identifiers that were erased.
	 * @return int Rows removed.
	 */
	public function eraseObjects( string $kind, array $objectIds ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table   = MigrationRunner::table( 'scan_candidates' );
		$removed = 0;

		foreach ( $objectIds as $objectId ) {
			if ( $objectId < 1 ) {
				continue;
			}

			$sql   = 'DELETE FROM ' . $table . ' WHERE kind = %s AND object_id = %d';
			$count = $wpdb->query( $wpdb->prepare( $sql, $kind, $objectId ) );

			if ( \is_int( $count ) ) {
				$removed += $count;
			}
		}

		return $removed;
	}

	/**
	 * `code:weight` pairs, the shape the log uses for `detectors`.
	 *
	 * @param ScanCandidate $candidate Candidate.
	 * @return string
	 */
	private static function encodeReasons( ScanCandidate $candidate ): string {
		$codes = array();

		foreach ( $candidate->reasons() as $reason ) {
			$codes[] = $reason->value;
		}

		return \substr( \implode( ',', $codes ), 0, 191 );
	}
}
