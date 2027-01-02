<?php
/**
 * Uninstall cleanup: removes every trace of the plugin (docs/TESTING.md T8.13, T14).
 *
 * WordPress loads only this file on uninstall, so it has to bring the autoloader itself. The real
 * work lives in Installer::uninstall() (unit-tested); the inline block below is the fallback for an
 * install whose `vendor/` directory was removed by hand — it must keep the same list of names.
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$antispam_autoload = __DIR__ . '/vendor/autoload.php';

if ( ! \class_exists( \AntiSpam\Platform\WordPress\Installer::class ) && \is_readable( $antispam_autoload ) ) {
	require_once $antispam_autoload;
}

if ( \class_exists( \AntiSpam\Platform\WordPress\Installer::class ) ) {
	\AntiSpam\Platform\WordPress\Installer::uninstall();

	return;
}

/**
 * Fallback cleanup without the autoloader: options, cron events and both tables.
 *
 * @return void
 */
function antispam_uninstall_site_fallback(): void {
	global $wpdb;

	\delete_option( 'antispam_settings' );
	\delete_option( 'antispam_version' );
	\delete_option( 'antispam_installed_at' );
	\delete_option( 'antispam_upgrade_notice' );
	\delete_option( 'antispam_schema_version' );
	\delete_option( 'antispam_early_daily' );
	\wp_clear_scheduled_hook( 'antispam_refresh_datasets' );
	\wp_clear_scheduled_hook( 'antispam_purge_retention' );

	$prefix = \is_object( $wpdb ) && isset( $wpdb->prefix ) && \is_string( $wpdb->prefix ) ? $wpdb->prefix : 'wp_';

	foreach ( array( 'decisions', 'suppressions', 'scan_candidates' ) as $antispam_suffix ) {
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table name built from $wpdb->prefix; identifiers cannot be prepare()d and uninstall must not leave rows behind.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . $prefix . 'antispam_' . $antispam_suffix );
	}
}

if ( \is_multisite() && \function_exists( 'get_sites' ) ) {
	foreach ( \get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	) as $antispam_site_id ) {
		\switch_to_blog( (int) $antispam_site_id );
		antispam_uninstall_site_fallback();
		\restore_current_blog();
	}
} else {
	antispam_uninstall_site_fallback();
}
