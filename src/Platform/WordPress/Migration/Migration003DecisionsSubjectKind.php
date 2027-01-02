<?php
/**
 * Migration 3: the decision log remembers *what kind* of subject its hash describes.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table name; the column name is a literal.

namespace AntiSpam\Platform\WordPress\Migration;

use AntiSpam\Core\Contract\MigrationInterface;

/**
 * Why this column exists (ADR-076): the "never touch this client" action starts from a log row, and
 * a suppression is keyed by `(subject_hash, subject_kind)`. Without the kind, the screen knew the hash
 * but not what it hashed, so the one-click action could not write a row the pipeline would ever match.
 * The hash itself is unchanged — this only records which subject it belongs to (`ip`, `email`, …).
 */
final class Migration003DecisionsSubjectKind implements MigrationInterface {

	/**
	 * Target schema version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 3;
	}

	/**
	 * Adds the column, once.
	 *
	 * The ALTER is guarded rather than repeated blindly: a migration that ran but whose version stamp
	 * failed must be safe to run again, and MySQL rejects a duplicate column.
	 *
	 * @return void
	 */
	public function up(): void {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return;
		}

		$table = MigrationRunner::table( 'decisions' );

		if ( $this->hasColumn( $table ) ) {
			return;
		}

		$wpdb->query( "ALTER TABLE {$table} ADD COLUMN subject_kind varchar(16) NOT NULL DEFAULT ''" );
	}

	/**
	 * Removes the column.
	 *
	 * @return void
	 */
	public function down(): void {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) ) {
			return;
		}

		$table = MigrationRunner::table( 'decisions' );

		if ( $this->hasColumn( $table ) ) {
			$wpdb->query( "ALTER TABLE {$table} DROP COLUMN subject_kind" );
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
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW COLUMNS FROM ' . $table . ' LIKE %s', 'subject_kind' ) );

		return \is_string( $found ) && '' !== $found;
	}
}
