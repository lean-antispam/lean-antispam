<?php
/**
 * Decision log writer and retention purger.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table names; every value is bound via $wpdb->prepare().

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Platform\WordPress\Cli\DecisionLogReaderInterface;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use Psr\Clock\ClockInterface;

/**
 * Stores aggregates only: hashed subject, action, score, reason codes. Never content or metadata.
 */
final class WpDecisionLog implements DecisionLogReaderInterface {

	/**
	 * Builds the log.
	 *
	 * @param ClockInterface $clock Injected clock.
	 * @param string         $salt Per-site salt for subject hashing.
	 */
	public function __construct(
		private readonly ClockInterface $clock,
		private readonly string $salt
	) {
	}

	/**
	 * Records one decision.
	 *
	 * @param Decision     $decision Decision.
	 * @param string       $kind Submission kind slug.
	 * @param Subject|null $subject Hashed subject, when one is available.
	 * @param string       $contentHash Body fingerprint (`Core\Support\ContentFingerprint`), '' when none.
	 * @return void
	 */
	public function record( Decision $decision, string $kind, ?Subject $subject = null, string $contentHash = '' ): void {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return;
		}

		$reasons = \array_map(
			static fn ( Reason $reason ): string => $reason->value,
			$decision->reasons()
		);

		/*
		 * A prepared INSERT, not `$wpdb->insert()`: the helper asks MySQL for the column list
		 * (`SHOW FULL COLUMNS`) the first time it writes a table in a request, which doubles the cost
		 * of the single write a blocked submission makes (ADR-057).
		 */
		$detectors = array();

		foreach ( $decision->score()->components() as $component ) {
			$detectors[] = $component->key() . ':' . $component->weight();
		}

		$query = $wpdb->prepare(
			'INSERT INTO ' . MigrationRunner::table( 'decisions' ) . ' (created_at, kind, action, score, reasons, subject_hash, subject_kind, content_hash, detectors, would_action) VALUES (%s, %s, %s, %d, %s, %s, %s, %s, %s, %s)',
			$this->clock->now()->format( 'Y-m-d H:i:s' ),
			\substr( $kind, 0, 32 ),
			$decision->action()->value,
			$decision->score()->value(),
			\substr( \implode( ',', $reasons ), 0, 191 ),
			null === $subject ? '' : $subject->hash( $this->salt ),
			// Without the kind the hash cannot be turned back into a suppression (ADR-076).
			null === $subject ? '' : $subject->kind(),
			// Fingerprint of the body, never the body itself (ADR-094): a value the add-on's detectors
			// read to recognise a repeated wave, and nothing else in the plugin ever asks about.
			\substr( $contentHash, 0, 16 ),
			// Per-detector breakdown, so a decision can be re-derived instead of guessed (ADR-098).
			\substr( \implode( ',', $detectors ), 0, 255 ),
			// What the thresholds wanted under dry run; empty when the action was taken for real.
			null === $decision->would() ? '' : $decision->would()->value
		);

		if ( \is_string( $query ) ) {
			$wpdb->query( $query );
		}
	}

	/**
	 * Deletes rows older than the retention window (T14).
	 *
	 * @param int $retentionDays Days to keep, minimum 1.
	 * @return int Number of deleted rows.
	 */
	public function purgeOlderThan( int $retentionDays ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table = MigrationRunner::table( 'decisions' );
		$query = $wpdb->prepare(
			'DELETE FROM ' . $table . ' WHERE created_at <= %s',
			$this->clock->now()->modify( '-' . \max( 1, $retentionDays ) . ' days' )->format( 'Y-m-d H:i:s' )
		);

		if ( ! \is_string( $query ) ) {
			return 0;
		}

		$deleted = $wpdb->query( $query );

		return \is_int( $deleted ) ? $deleted : 0;
	}

	/**
	 * Whether the log still holds rows a purge at this window would delete.
	 *
	 * The one question the export gate asks after a plan lapses (docs/WP-UI-PLAN.md U3.1): handing over
	 * what is about to be deleted is the whole point of the grace window, and with nothing older than
	 * the free window there is nothing to hand over.
	 *
	 * @param int $days Retention window to test against, minimum 1.
	 * @return bool
	 */
	public function hasRowsOlderThan( int $days ): bool {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}

		$query = $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . MigrationRunner::table( 'decisions' ) . ' WHERE created_at <= %s',
			$this->clock->now()->modify( '-' . \max( 1, $days ) . ' days' )->format( 'Y-m-d H:i:s' )
		);

		if ( ! \is_string( $query ) ) {
			return false;
		}

		return (int) $wpdb->get_var( $query ) > 0;
	}

	/**
	 * One row by primary key — the input of `wp antispam explain` (ADR-099).
	 *
	 * @param int $id Row id.
	 * @return array<string,mixed>|null
	 */
	public function find( int $id ): ?array {
		global $wpdb;

		if ( $id <= 0 || ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_row' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return null;
		}

		$query = $wpdb->prepare(
			'SELECT id, created_at, kind, action, score, reasons, subject_hash, subject_kind, content_hash, detectors, would_action FROM ' . MigrationRunner::table( 'decisions' ) . ' WHERE id = %d',
			$id
		);

		if ( ! \is_string( $query ) ) {
			return null;
		}

		$row = $wpdb->get_row( $query, \ARRAY_A );

		return \is_array( $row ) ? $row : null;
	}

	/**
	 * Aggregates over a window: what was blocked, why, and how the volume moved (ADR-077).
	 *
	 * No new storage and no new query per row: the same table the log already writes, read three ways.
	 * `reasons` is a comma-separated column, so a block caused by two detectors counts once per reason —
	 * that is the useful reading ("how often was the honeypot the reason"), not "how many rows".
	 *
	 * @param int $days Look-back window in days.
	 * @return array{actions:array<string,int>,reasons:array<string,int>,daily:array<string,int>}
	 */
	public function analytics( int $days = 30 ): array {
		global $wpdb;

		$out = array(
			'actions' => array(),
			'reasons' => array(),
			'daily'   => array(),
		);

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_results' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return $out;
		}

		$table = MigrationRunner::table( 'decisions' );
		$since = $this->clock->now()->modify( '-' . \max( 1, $days ) . ' days' )->format( 'Y-m-d H:i:s' );

		$out['actions'] = $this->summary( $days );

		$reasonQuery = $wpdb->prepare(
			'SELECT reasons, COUNT(1) AS total FROM ' . $table . ' WHERE created_at >= %s GROUP BY reasons',
			$since
		);

		if ( \is_string( $reasonQuery ) ) {
			foreach ( (array) $wpdb->get_results( $reasonQuery, \ARRAY_A ) as $row ) {
				if ( ! \is_array( $row ) || ! isset( $row['reasons'], $row['total'] ) || ! \is_numeric( $row['total'] ) ) {
					continue;
				}

				$total = (int) $row['total'];

				foreach ( \explode( ',', (string) $row['reasons'] ) as $code ) {
					$code = \trim( $code );

					if ( '' !== $code ) {
						$out['reasons'][ $code ] = ( $out['reasons'][ $code ] ?? 0 ) + $total;
					}
				}
			}

			\arsort( $out['reasons'] );
		}

		$dailyQuery = $wpdb->prepare(
			'SELECT DATE(created_at) AS day, COUNT(1) AS total FROM ' . $table . ' WHERE created_at >= %s GROUP BY day ORDER BY day',
			$since
		);

		if ( \is_string( $dailyQuery ) ) {
			foreach ( (array) $wpdb->get_results( $dailyQuery, \ARRAY_A ) as $row ) {
				if ( ! \is_array( $row ) || ! isset( $row['day'], $row['total'] ) || ! \is_numeric( $row['total'] ) ) {
					continue;
				}

				$day = $row['day'];

				if ( \is_string( $day ) && '' !== $day ) {
					$out['daily'][ $day ] = (int) $row['total'];
				}
			}
		}

		return $out;
	}

	/**
	 * Newest decisions inside a window, for the export (ADR-075).
	 *
	 * Aggregates only, exactly like the rows themselves: hashed subject, action, score, reasons. The
	 * limit is a hard bound, because an export must never become a way to exhaust the database.
	 *
	 * @param int $days   Look-back window in days.
	 * @param int $limit  Maximum rows, 1..20000.
	 * @param int $offset Rows to skip, for the screen's pager.
	 * @return list<array<string,mixed>>
	 */
	public function recent( int $days = 30, int $limit = 5000, int $offset = 0 ): array {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_results' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return array();
		}

		$table = MigrationRunner::table( 'decisions' );
		$query = $wpdb->prepare(
			'SELECT id, created_at, kind, action, score, reasons, subject_hash, subject_kind, detectors, would_action FROM ' . $table . ' WHERE created_at >= %s ORDER BY id DESC LIMIT %d OFFSET %d',
			$this->clock->now()->modify( '-' . \max( 1, $days ) . ' days' )->format( 'Y-m-d H:i:s' ),
			\max( 1, \min( $limit, 20000 ) ),
			\max( 0, $offset )
		);

		if ( ! \is_string( $query ) ) {
			return array();
		}

		$rows = $wpdb->get_results( $query, \ARRAY_A );
		$out  = array();

		if ( \is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( \is_array( $row ) ) {
					$out[] = $row;
				}
			}
		}

		return $out;
	}

	/**
	 * How many decisions sit inside a window — the total the screen's pager divides into pages.
	 *
	 * @param int $days Look-back window in days.
	 * @return int
	 */
	public function countRecent( int $days = 30 ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table = MigrationRunner::table( 'decisions' );
		$count = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(1) FROM ' . $table . ' WHERE created_at >= %s',
				$this->clock->now()->modify( '-' . \max( 1, $days ) . ' days' )->format( 'Y-m-d H:i:s' )
			)
		);

		return \is_numeric( $count ) ? (int) $count : 0;
	}

	/**
	 * Aggregate counters for a period, used by the dashboard and reports.
	 *
	 * @param int $days Look-back window in days.
	 * @return array<string,int> Action => count.
	 */
	public function summary( int $days = 30 ): array {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_results' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return array();
		}

		$table = MigrationRunner::table( 'decisions' );
		$query = $wpdb->prepare(
			'SELECT action, COUNT(1) AS total FROM ' . $table . ' WHERE created_at >= %s GROUP BY action',
			$this->clock->now()->modify( '-' . \max( 1, $days ) . ' days' )->format( 'Y-m-d H:i:s' )
		);

		if ( ! \is_string( $query ) ) {
			return array();
		}

		$rows = $wpdb->get_results( $query, \ARRAY_A );
		$out  = array();

		if ( \is_array( $rows ) ) {
			foreach ( $rows as $row ) {
				if ( \is_array( $row ) && isset( $row['action'], $row['total'] ) && \is_scalar( $row['action'] ) && \is_numeric( $row['total'] ) ) {
					$out[ (string) $row['action'] ] = (int) $row['total'];
				}
			}
		}

		return $out;
	}
}
