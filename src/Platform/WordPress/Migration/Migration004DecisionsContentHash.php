<?php
/**
 * Migration 4: the log remembers a body's fingerprint, so a second identical wave can be recognised.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table name; the column and index names are literals.

namespace AntiSpam\Platform\WordPress\Migration;

use AntiSpam\Core\Contract\MigrationInterface;

/**
 * Why this column exists (ADR-094): "the exact text of this campaign was already stopped here" cannot
 * be answered from the log without something to compare. Only the fingerprint is stored — never the
 * body — and it is written by the same INSERT that already writes the row, so the cost is one column,
 * not one query. Free keeps the protection it has; the two detectors that read the column are the
 * add-on's, which is why an install without it simply writes a value nothing asks about.
 */
final class Migration004DecisionsContentHash implements MigrationInterface {

	/**
	 * Fingerprint length; matches `Core\Support\ContentFingerprint::LENGTH`.
	 */
	private const WIDTH = 16;

	/**
	 * Target schema version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 4;
	}

	/**
	 * Adds the column and its index, once each.
	 *
	 * Guarded the same way as migration 3: a run whose version stamp failed must be safe to repeat, and
	 * MySQL rejects a duplicate column or index. The index matters — the detector asks "how many rows
	 * share this fingerprint" on every submission that reaches it.
	 *
	 * @return void
	 */
	public function up(): void {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return;
		}

		$table = MigrationRunner::table( 'decisions' );

		if ( ! $this->hasColumn( $table ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN content_hash char(" . self::WIDTH . ") NOT NULL DEFAULT ''" );
		}

		if ( ! $this->hasIndex( $table ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD INDEX content_hash (content_hash)" );
		}
	}

	/**
	 * Removes the index and the column.
	 *
	 * @return void
	 */
	public function down(): void {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) ) {
			return;
		}

		$table = MigrationRunner::table( 'decisions' );

		if ( $this->hasIndex( $table ) ) {
			$wpdb->query( "ALTER TABLE {$table} DROP INDEX content_hash" );
		}

		if ( $this->hasColumn( $table ) ) {
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN content_hash" );
		}
	}

	/**
	 * Whether the column is already there.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private function hasColumn( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- plugin-owned table name from MigrationRunner::table(); the pattern is bound.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', 'content_hash' ) );

		return \is_string( $found ) && '' !== $found;
	}

	/**
	 * Whether the index is already there.
	 *
	 * @param string $table Full table name.
	 * @return bool
	 */
	private function hasIndex( string $table ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- plugin-owned table name from MigrationRunner::table(); the index name is bound.
		$found = $wpdb->get_row( $wpdb->prepare( 'SHOW INDEX FROM ' . $table . ' WHERE Key_name = %s', 'content_hash' ) );

		return null !== $found;
	}
}
