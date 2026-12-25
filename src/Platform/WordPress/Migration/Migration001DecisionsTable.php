<?php
/**
 * Migration 1: aggregate decision log (no message bodies, no raw addresses).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table names; every value is bound via $wpdb->prepare().

namespace AntiSpam\Platform\WordPress\Migration;

use AntiSpam\Core\Contract\MigrationInterface;

/**
 * One row per decision, keyed by hashed subject: enough for stats, useless for profiling a visitor.
 */
final class Migration001DecisionsTable implements MigrationInterface {

	/**
	 * Target schema version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 1;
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
			throw new \RuntimeException( 'dbDelta() is unavailable; the decisions table was not created.' );
		}

		$table   = MigrationRunner::table( 'decisions' );
		$collate = \is_object( $wpdb ) && \method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';

		\dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				created_at datetime NOT NULL,
				kind varchar(32) NOT NULL,
				action varchar(16) NOT NULL,
				score smallint(5) unsigned NOT NULL DEFAULT 0,
				reasons varchar(191) NOT NULL DEFAULT '',
				subject_hash char(64) NOT NULL DEFAULT '',
				PRIMARY KEY  (id),
				KEY created_at (created_at),
				KEY action_created (action, created_at),
				KEY subject_hash (subject_hash)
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

		$table = MigrationRunner::table( 'decisions' );

		if ( \is_object( $wpdb ) && \method_exists( $wpdb, 'query' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is plugin-owned, built from the site prefix.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $table );
		}
	}
}
