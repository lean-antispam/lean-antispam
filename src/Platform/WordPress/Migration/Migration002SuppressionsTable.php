<?php
/**
 * Migration 2: suppression (allow/deny) list keyed by hashed subject.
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
 * Expiry is stored so a suppression can be temporary; the unique key makes `suppress()` idempotent.
 */
final class Migration002SuppressionsTable implements MigrationInterface {

	/**
	 * Target schema version.
	 *
	 * @return int
	 */
	public function version(): int {
		return 2;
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
			throw new \RuntimeException( 'dbDelta() is unavailable; the suppressions table was not created.' );
		}

		$table   = MigrationRunner::table( 'suppressions' );
		$collate = \is_object( $wpdb ) && \method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';

		\dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				subject_hash char(64) NOT NULL,
				subject_kind varchar(16) NOT NULL,
				reason varchar(32) NOT NULL,
				created_at datetime NOT NULL,
				expires_at datetime NULL DEFAULT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY subject_unique (subject_hash, subject_kind),
				KEY expires_at (expires_at)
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

		$table = MigrationRunner::table( 'suppressions' );

		if ( \is_object( $wpdb ) && \method_exists( $wpdb, 'query' ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is plugin-owned, built from the site prefix.
			$wpdb->query( 'DROP TABLE IF EXISTS ' . $table );
		}
	}
}
