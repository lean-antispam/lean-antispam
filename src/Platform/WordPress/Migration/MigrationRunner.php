<?php
/**
 * Applies schema migrations in order and records the version (docs/PLAN.md S4).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Migration;

use AntiSpam\Core\Contract\MigrationInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Platform\WordPress\Adapter\WpEventDispatcher;
use InvalidArgumentException;

/**
 * Version bookkeeping lives in an option; migrations must be idempotent and reversible (T15.5).
 */
final class MigrationRunner {

	/**
	 * Option holding the applied schema version.
	 */
	public const VERSION_OPTION = 'antispam_schema_version';

	/**
	 * Registered migrations, sorted by version.
	 *
	 * @var list<MigrationInterface>
	 */
	private readonly array $migrations;

	/**
	 * Builds the runner.
	 *
	 * @param iterable<MigrationInterface> $migrations Migrations in any order.
	 * @param SettingsRepositoryInterface  $settings Settings port (kept for future feature toggles).
	 * @param WpEventDispatcher            $events Telemetry.
	 * @param string                       $versionOption Option holding the applied version — the add-on
	 *                                                     keeps its own, so one plugin's schema version can
	 *                                                     never stand in for another's (ADR-085).
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		iterable $migrations,
		private readonly SettingsRepositoryInterface $settings,
		private readonly WpEventDispatcher $events = new WpEventDispatcher(),
		private readonly string $versionOption = self::VERSION_OPTION
	) {
		$sorted   = array();
		$versions = array();

		foreach ( $migrations as $migration ) {
			$version = $migration->version();

			if ( \in_array( $version, $versions, true ) ) {
				throw new InvalidArgumentException( 'Migration versions must be unique.' );
			}

			$versions[]                      = $version;
			$sorted[ $migration->version() ] = $migration;
		}

		\ksort( $sorted );
		$this->migrations = \array_values( $sorted );

		$this->assertOrdered();
	}

	/**
	 * Runs every migration newer than the stored version.
	 *
	 * @return int Number of applied migrations.
	 */
	public function migrate(): int {
		$current = $this->currentVersion();
		$applied = 0;

		foreach ( $this->migrations as $migration ) {
			if ( $migration->version() <= $current ) {
				continue;
			}

			$migration->up();
			$this->storeVersion( $migration->version() );
			++$applied;

			$this->events->dispatch( 'schema.migrated', array( 'version' => $migration->version() ) );
		}

		return $applied;
	}

	/**
	 * Rolls back down to (and including) the given version.
	 *
	 * @param int $targetVersion Version to return to.
	 * @return int Number of reverted migrations.
	 */
	public function rollback( int $targetVersion ): int {
		$current  = $this->currentVersion();
		$reverted = 0;

		foreach ( \array_reverse( $this->migrations ) as $migration ) {
			if ( $migration->version() <= $targetVersion || $migration->version() > $current ) {
				continue;
			}

			$migration->down();
			++$reverted;

			$this->events->dispatch( 'schema.reverted', array( 'version' => $migration->version() ) );
		}

		$this->storeVersion( \max( 0, $targetVersion ) );

		return $reverted;
	}

	/**
	 * Highest known migration version.
	 *
	 * @return int
	 */
	public function latestVersion(): int {
		$last = 0;

		foreach ( $this->migrations as $migration ) {
			$last = \max( $last, $migration->version() );
		}

		return $last;
	}

	/**
	 * Stored schema version.
	 *
	 * @return int
	 */
	public function currentVersion(): int {
		$stored = \get_option( $this->versionOption, 0 );

		return \is_numeric( $stored ) ? (int) $stored : 0;
	}

	/**
	 * Persists the schema version.
	 *
	 * @param int $version Version.
	 * @return void
	 */
	private function storeVersion( int $version ): void {
		\update_option( $this->versionOption, $version, false );

		// Keep the settings revision moving so caches keyed by it are invalidated by a schema change.
		$this->settings->set( SettingKey::RetentionDays, $this->settings->get( SettingKey::RetentionDays ) );
	}

	/**
	 * Default migration set — the free plugin's own tables.
	 *
	 * The custom-lists table is not here: it belongs to the add-on that sells the feature, and its
	 * migration runs from there with its own version option (ADR-085).
	 *
	 * @return list<MigrationInterface>
	 */
	public static function defaultMigrations(): array {
		return array(
			new Migration001DecisionsTable(),
			new Migration002SuppressionsTable(),
			new Migration003DecisionsSubjectKind(),
			new Migration004DecisionsContentHash(),
			new Migration005DecisionsBreakdown(),
			new Migration006ScanCandidatesTable(),
		);
	}

	/**
	 * Table name prefix helper shared by migrations.
	 *
	 * @param string $suffix Table suffix.
	 * @return string
	 */
	public static function table( string $suffix ): string {
		global $wpdb;

		$prefix = \is_object( $wpdb ) && isset( $wpdb->prefix ) && \is_string( $wpdb->prefix ) ? $wpdb->prefix : 'wp_';

		return $prefix . 'antispam_' . $suffix;
	}

	/**
	 * Retention setting as a positive number of days.
	 *
	 * @return int
	 */
	public function retentionDays(): int {
		return \max( 1, $this->settings->get( SettingKey::RetentionDays )->asInt() );
	}

	/**
	 * Guard against misordered migrations at construction time.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	private function assertOrdered(): void {
		$previous = 0;

		foreach ( $this->migrations as $migration ) {
			if ( $migration->version() <= $previous ) {
				throw new InvalidArgumentException( 'Migration versions must be unique and increasing.' );
			}

			$previous = $migration->version();
		}
	}
}
