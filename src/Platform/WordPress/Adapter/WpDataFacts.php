<?php
/**
 * The WordPress answer to `DataFactsInterface` (docs/WP-UI-PLAN.md U5).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Platform\WordPress\Admin\DataFactsInterface;
use AntiSpam\Platform\WordPress\Cli\SiteFactsInterface;
use AntiSpam\Platform\WordPress\Cron;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Shared\SystemClock;
use Psr\Clock\ClockInterface;

/**
 * Counts only what the plugin itself created. A table that does not exist (the add-on's list table on
 * a free site) is reported as `null` and printed as a dash — never as zero, which would be a lie.
 */
final class WpDataFacts implements DataFactsInterface {

	/**
	 * Builds the reader.
	 *
	 * @param SettingsRepositoryInterface $settings Settings, for the retention window.
	 * @param SiteFactsInterface          $site Version, schema and dataset files.
	 * @param DatasetUpdater|null         $updater Dataset files, asked which ones have a `.previous` copy.
	 * @param RetentionPolicy             $retention Retention ceiling, for the window.
	 * @param ClockInterface              $clock Clock, for the window start.
	 */
	public function __construct(
		private readonly SettingsRepositoryInterface $settings = new WpSettingsRepository(),
		private readonly SiteFactsInterface $site = new \AntiSpam\Platform\WordPress\Cli\WpSiteFacts(),
		private readonly ?DatasetUpdater $updater = null,
		private readonly RetentionPolicy $retention = new RetentionPolicy(),
		private readonly ClockInterface $clock = new SystemClock()
	) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function facts(): array {
		$window   = $this->retention->days( $this->settings->get( SettingKey::RetentionDays )->asInt() );
		$since    = \gmdate( 'Y-m-d H:i:s', $this->clock->now()->getTimestamp() - ( $window * \DAY_IN_SECONDS ) );
		$datasets = \array_keys( $this->site->datasetFiles() );
		$rollback = array();

		foreach ( $datasets as $file ) {
			if ( null !== $this->updater && $this->updater->hasRollback( $file ) ) {
				$rollback[] = $file;
			}
		}

		return array(
			'rows'         => $this->count( MigrationRunner::table( 'decisions' ), 'created_at >= %s', $since ),
			'suppressions' => $this->count( MigrationRunner::table( 'suppressions' ) ),
			'candidates'   => $this->count( MigrationRunner::table( 'scan_candidates' ) ),
			'lists'        => $this->listCount(),
			'datasets'     => \array_map( 'strval', $datasets ),
			'rollbacks'    => $rollback,
			'next_purge'   => $this->nextPurge(),
		);
	}

	/**
	 * Rows in a plugin-owned table, optionally filtered.
	 *
	 * @param string      $table  Table name, already prefixed.
	 * @param string|null $where  Prepared `WHERE` fragment, or null for the whole table.
	 * @param string|null $value  Value for the single placeholder in `$where`.
	 * @return int
	 */
	private function count( string $table, ?string $where = null, ?string $value = null ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned table, name built from $wpdb->prefix by MigrationRunner::table(); the one value goes through prepare().
		$sql = 'SELECT COUNT(*) FROM ' . $table . ( null === $where ? '' : ' WHERE ' . $where );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter -- see above; identifiers cannot be prepare()d.
		$result = null === $value ? $wpdb->get_var( $sql ) : $wpdb->get_var( $wpdb->prepare( $sql, $value ) );

		return \is_scalar( $result ) ? (int) $result : 0;
	}

	/**
	 * Patterns in the add-on's list table, or null when that table does not exist on this site.
	 *
	 * @return int|null
	 */
	private function listCount(): ?int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) || ! isset( $wpdb->prefix ) ) {
			return null;
		}

		$table = (string) $wpdb->prefix . 'antispam_lists';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- table existence probe for a table name built from $wpdb->prefix.
		$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		return null === $exists ? null : $this->count( $table );
	}

	/**
	 * Timestamp of the next retention purge, or 0 when the job is not scheduled.
	 *
	 * @return int
	 */
	private function nextPurge(): int {
		if ( ! \function_exists( 'wp_next_scheduled' ) ) {
			return 0;
		}

		$next = \wp_next_scheduled( Cron::HOOK_PURGE );

		return \is_int( $next ) ? $next : 0;
	}
}
