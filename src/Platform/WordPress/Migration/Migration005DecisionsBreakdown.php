<?php
/**
 * Migration 5: the log learns what a decision was made of, and what dry run would have done.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table name; the column names are literals.

namespace AntiSpam\Platform\WordPress\Migration;

use AntiSpam\Core\Contract\MigrationInterface;

/**
 * Why these two columns exist (ADR-098):
 *
 * - `detectors` keeps "key:weight" per contributing detector. Until now the row stored `score` and the
 *   reason codes but not the individual weights, so a decision could be described but never re-derived.
 *   `explain` (screen, CLI, export) needs the actual arithmetic.
 * - `would_action` keeps what the thresholds wanted when dry run downgraded the action to `allow`.
 *   The alternative — recomputing it later — is wrong by construction: thresholds change, and the log
 *   must answer "what would have happened" months afterwards.
 *
 * Both are additive with a default, so the migration is a metadata change on MySQL 8 / MariaDB 10.11
 * and old rows stay valid (`detectors` empty simply means "recorded before 1.3").
 */
final class Migration005DecisionsBreakdown implements MigrationInterface {

	/**
	 * Target schema version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 5;
	}

	/**
	 * Adds both columns, once each.
	 *
	 * Guarded like migrations 3 and 4: a run whose version stamp failed must be safe to repeat, and
	 * MySQL rejects a duplicate column.
	 *
	 * @return void
	 */
	public function up(): void {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return;
		}

		$table = MigrationRunner::table( 'decisions' );

		if ( ! $this->hasColumn( $table, 'detectors' ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN detectors varchar(255) NOT NULL DEFAULT ''" );
		}

		if ( ! $this->hasColumn( $table, 'would_action' ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN would_action varchar(16) NOT NULL DEFAULT ''" );
		}
	}

	/**
	 * Removes both columns.
	 *
	 * @return void
	 */
	public function down(): void {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) ) {
			return;
		}

		$table = MigrationRunner::table( 'decisions' );

		if ( $this->hasColumn( $table, 'would_action' ) ) {
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN would_action" );
		}

		if ( $this->hasColumn( $table, 'detectors' ) ) {
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN detectors" );
		}
	}

	/**
	 * Whether a column is already there.
	 *
	 * @param string $table Full table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	private function hasColumn( string $table, string $column ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- plugin-owned table name from MigrationRunner::table(); the pattern is bound.
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', $column ) );

		return \is_string( $found ) && '' !== $found;
	}
}
