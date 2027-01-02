<?php
/**
 * Migration 6: where the scan keeps its candidates.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table name; the schema is a literal.

namespace AntiSpam\Platform\WordPress\Migration;

use AntiSpam\Core\Contract\MigrationInterface;

/**
 * Why a table of its own instead of rows in `decisions` (P7.3):
 *
 * - The scan is a *state machine* — pending, applied, skipped — and the log is append-only history.
 *   Mixing the two would make `analytics()` count hypothetical decisions as real ones.
 * - The list has to survive a page reload and a closed browser; that needs `(scan_id, state,
 *   object_id)` as a key, and the log's keys are `created_at`/`subject_hash`.
 * - Nothing personal is stored here: an object identifier, a score, reason *codes* and an actor id.
 *   The comment body never leaves the row it already lives in (ADR-009), and the eraser deletes
 *   candidates by `(kind, object_id)` when the underlying comment or user is erased.
 */
final class Migration006ScanCandidatesTable implements MigrationInterface {

	/**
	 * Target schema version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 6;
	}

	/**
	 * Creates the table.
	 *
	 * @return void
	 * @throws \RuntimeException When dbDelta() is unavailable, so the runner never records a phantom version.
	 */
	public function up(): void {
		global $wpdb;

		if ( ! \function_exists( 'dbDelta' ) ) {
			$upgrade = \ABSPATH . 'wp-admin/includes/upgrade.php';

			if ( \is_readable( $upgrade ) ) {
				require_once $upgrade;
			}
		}

		if ( ! \function_exists( 'dbDelta' ) ) {
			// Never let the runner record a version for a schema that was not created.
			throw new \RuntimeException( 'dbDelta() is unavailable; the scan candidates table was not created.' );
		}

		$table   = MigrationRunner::table( 'scan_candidates' );
		$collate = \is_object( $wpdb ) && \method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';

		\dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				scan_id varchar(32) NOT NULL DEFAULT '',
				kind varchar(16) NOT NULL DEFAULT '',
				object_id bigint(20) unsigned NOT NULL DEFAULT 0,
				score smallint(5) unsigned NOT NULL DEFAULT 0,
				action varchar(16) NOT NULL DEFAULT '',
				would_action varchar(16) NOT NULL DEFAULT '',
				reasons varchar(191) NOT NULL DEFAULT '',
				state varchar(16) NOT NULL DEFAULT 'pending',
				applied_by bigint(20) unsigned NOT NULL DEFAULT 0,
				scanned_at datetime NOT NULL DEFAULT '1970-01-01 00:00:00',
				applied_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				KEY scan_state (scan_id,state,object_id),
				KEY kind_object (kind,object_id),
				KEY scanned_at (scanned_at)
			) {$collate};"
		);
	}

	/**
	 * Drops the table.
	 *
	 * @return void
	 */
	public function down(): void {
		global $wpdb;

		$table = MigrationRunner::table( 'scan_candidates' );

		if ( \is_object( $wpdb ) && \method_exists( $wpdb, 'query' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is plugin-owned, built from the site prefix.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $table );
		}
	}
}
