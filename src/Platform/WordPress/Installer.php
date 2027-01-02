<?php
/**
 * Activation, deactivation and upgrade bookkeeping.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress;

use AntiSpam\Core\Domain\TelemetryEvent;
use AntiSpam\Core\Domain\TelemetryName;
use AntiSpam\Platform\WordPress\Admin\UpgradeNotice;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpDatasetStamp;
use AntiSpam\Platform\WordPress\Adapter\WpEarlyStats;
use AntiSpam\Platform\WordPress\Adapter\PlanMilestone;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Support\DatasetRefreshPolicy;
use AntiSpam\Platform\WordPress\Support\LicenseLapse;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Platform\WordPress\Support\SiteBackup;
use AntiSpam\Platform\WordPress\Adapter\WpTelemetry;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;

/**
 * Stateless: everything lives in options so a failed request cannot leave half-applied state.
 */
final class Installer {

	/**
	 * Option holding the installed plugin version.
	 */
	public const VERSION_OPTION = 'antispam_version';

	/**
	 * Option holding the timestamp of the first activation (ADR-238).
	 */
	public const INSTALLED_OPTION = 'antispam_installed_at';

	/**
	 * Cron hook refreshing datasets.
	 */
	public const CRON_HOOK = Cron::HOOK_DATASETS;

	/**
	 * Runs on activation: defaults, cron, version stamp.
	 *
	 * @return void
	 */
	public static function activate(): void {
		self::maybeUpgrade();

		// The licence key and the trial timestamp are the add-on's options: it creates them on its own
		// activation, with autoload off, because only it ever reads them (ADR-062, ADR-084). A catalog
		// build therefore ships no secret-bearing option at all.
		$cron = new Cron( new \AntiSpam\Shared\SystemClock() );
		$cron->schedule( ( new DatasetRefreshPolicy() )->recurrence( EntitlementRegistry::provider()->entitlement() ) );

		( new MigrationRunner( MigrationRunner::defaultMigrations(), new WpSettingsRepository() ) )->migrate();

		// Opt-in only: a no-op unless the owner ticked the box, and never a per-request write.
		( new WpTelemetry( new WpSettingsRepository() ) )->record( TelemetryEvent::of( TelemetryName::Activation ) );

		\update_option( self::VERSION_OPTION, self::installedVersion(), false );

		// The first activation wins: a reactivation must not make an old install look fresh.
		if ( false === \get_option( self::INSTALLED_OPTION, false ) ) {
			\update_option( self::INSTALLED_OPTION, \time(), false );
		}
	}

	/**
	 * Runs on deactivation: unschedules cron, keeps data.
	 *
	 * @return void
	 */
	public static function deactivate(): void {
		( new Cron( new \AntiSpam\Shared\SystemClock() ) )->unschedule();
	}

	/**
	 * Runs on every boot; upgrades only when the stored version differs.
	 *
	 * @return void
	 */
	public static function maybeUpgrade(): void {
		$stored = \get_option( self::VERSION_OPTION, '' );
		$stored = \is_string( $stored ) ? $stored : '';

		/*
		 * The schema version is checked as well as the plugin version. A release that adds a migration
		 * without changing the plugin version string used to upgrade nothing at all: the site kept its
		 * old schema and the new column silently never appeared — while the writer already names it,
		 * so every insert failed. Cheaper to compare one more option than to depend on a version bump
		 * happening to be present (found on a real 1.2.0 install after ADR-094).
		 */
		$applied = (int) \get_option( MigrationRunner::VERSION_OPTION, 0 );
		$latest  = self::latestSchemaVersion();

		if ( self::installedVersion() === $stored && $applied >= $latest ) {
			return;
		}

		\do_action( 'antispam_before_upgrade', $stored );

		( new MigrationRunner( MigrationRunner::defaultMigrations(), new WpSettingsRepository() ) )->migrate();

		\update_option( self::VERSION_OPTION, self::installedVersion(), false );
		\do_action( 'antispam_upgraded', $stored, self::installedVersion() );
	}

	/**
	 * Highest migration version this build knows about.
	 *
	 * @return int
	 */
	public static function latestSchemaVersion(): int {
		$latest = 0;

		foreach ( MigrationRunner::defaultMigrations() as $migration ) {
			$latest = \max( $latest, $migration->version() );
		}

		return $latest;
	}

	/**
	 * Installed plugin version.
	 *
	 * @return string
	 */
	public static function installedVersion(): string {
		return \defined( 'ANTISPAM_VERSION' ) ? ANTISPAM_VERSION : '1.0.0';
	}

	/**
	 * Returns every option name the plugin owns (used by uninstall and tests).
	 *
	 * @return list<string>
	 */
	public static function ownedOptions(): array {
		// The licence rows stay listed even though only the add-on writes them: a site that deactivates
		// and deletes the free plugin must not leave a key behind in the database (ADR-084).
		return array( WpSettingsRepository::OPTION, self::VERSION_OPTION, self::INSTALLED_OPTION, UpgradeNotice::OPTION, MigrationRunner::VERSION_OPTION, WpTelemetry::OPTION, WpDatasetStamp::OPTION, PlanMilestone::OPTION, PlanMilestone::LOST_OPTION, LicenseOptions::KEY, LicenseOptions::TRIAL_STARTED, LicenseOptions::EXPIRY_EMAIL, LicenseOptions::EXPIRY_NOTICE, LicenseOptions::EXPIRY_NOTICE_UI, LicenseOptions::STATE_NOTICE, LicenseOptions::MAIL_FAILED, LicenseLapse::OPTION, LicenseLapse::WAS_ENTITLED, WpEarlyStats::OPTION, SiteBackup::SNAPSHOT_OPTION );
	}

	/**
	 * Tables the plugin owns on the current site.
	 *
	 * @return list<string>
	 */
	public static function ownedTables(): array {
		// `antispam_lists` is absent on purpose: the table belongs to the add-on, which drops it in its
		// own `uninstall.php`. A free plugin that deleted a paying customer's allow/deny lists on
		// uninstall would be destroying data it never created (ADR-085).
		return array(
			MigrationRunner::table( 'decisions' ),
			MigrationRunner::table( 'suppressions' ),
			MigrationRunner::table( 'scan_candidates' ),
		);
	}

	/**
	 * Removes this site's data: options, cron events and both tables (T8.13, T14).
	 *
	 * Anything less leaves hashed visitor data behind after the user deleted the plugin, which is
	 * exactly what the privacy section of the readme promises not to do.
	 *
	 * @return void
	 */
	public static function uninstallSite(): void {
		global $wpdb;

		foreach ( self::ownedOptions() as $option ) {
			\delete_option( $option );
		}

		\wp_clear_scheduled_hook( self::CRON_HOOK );
		\wp_clear_scheduled_hook( Cron::HOOK_PURGE );

		// Rate-limit counters are option rows that carry a subject hash, and a visitor who stops
		// submitting never rolls theirs over (T14).
		WpRateLimiter::purge();

		foreach ( self::ownedTables() as $table ) {
			if ( \is_object( $wpdb ) && \method_exists( $wpdb, 'query' ) ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, PluginCheck.Security.DirectDB.UnescapedDBParameter -- uninstall must drop the two plugin-owned tables (names from ownedTables(), built from $wpdb->prefix); identifiers cannot be prepare()d.
				$wpdb->query( 'DROP TABLE IF EXISTS ' . $table );
			}
		}
	}

	/**
	 * Uninstall entry point: every site in the network, or just the current one.
	 *
	 * @return void
	 */
	public static function uninstall(): void {
		if ( ! \is_multisite() || ! \function_exists( 'get_sites' ) ) {
			self::uninstallSite();

			return;
		}

		foreach ( \get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		) as $site_id ) {
			\switch_to_blog( $site_id );
			self::uninstallSite();
			\restore_current_blog();
		}
	}
}
