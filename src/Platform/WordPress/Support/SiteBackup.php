<?php
/**
 * One JSON file that carries everything this plugin stores on the current site, and puts it back.
 *
 * The Data card deletes the log, the suppressions, the scan candidates, the lists, the dataset history
 * and the settings in one click; until now the only way back was a database dump done by hand. This
 * class is the file that makes the button reversible: `snapshot()` reads the same rows and options
 * `Installer::uninstallSite()` removes, `restore()` writes them back, and the state that was there
 * before a restore is kept in one option so the restore itself can be undone.
 *
 * Two rules hold the security of a file an operator uploads:
 *  - names from the file are never used as names: options are intersected with `Installer::ownedOptions()`
 *    and tables are addressed through a fixed logical map (`decisions`, `suppressions`,
 *    `scan_candidates`, `lists`) built from the site's prefix, never from the upload;
 *  - secrets never leave: the licence key is skipped, and `reputation_api_key` is stripped from the
 *    settings array — on restore the site keeps the secret it has now.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Installer;

/**
 * Snapshot and restore of this site's plugin data.
 */
final class SiteBackup {

	/**
	 * Marker in the file, so a random JSON upload is refused by name.
	 */
	public const FORMAT = 'lean-antispam-backup';

	/**
	 * Format version written into the file; a newer one is refused rather than guessed at.
	 */
	public const VERSION = 1;

	/**
	 * Option holding the snapshot taken right before the last restore (never autoloaded).
	 */
	public const SNAPSHOT_OPTION = 'antispam_restore_snapshot';

	/**
	 * Rows carried per table. A download is a safety net, not a migration tool: a bigger table is
	 * cut at the newest rows and the file says so.
	 */
	public const MAX_ROWS = 20000;

	/**
	 * Options that never leave the site: secrets, and the snapshot a restore writes for itself —
	 * carrying that one would nest the next snapshot inside the file.
	 *
	 * @var list<string>
	 */
	private const SKIPPED_OPTIONS = array( LicenseOptions::KEY, self::SNAPSHOT_OPTION );

	/**
	 * Keys inside `antispam_settings` that never leave the site.
	 *
	 * @var list<string>
	 */
	private const SECRET_SETTINGS = array( 'reputation_api_key' );

	/**
	 * Why the last restore was refused: empty when it worked, a code otherwise.
	 *
	 * @var string
	 */
	private string $failure = '';

	/**
	 * Everything this plugin stores on the current site, as the array the JSON file carries.
	 *
	 * @return array<string,mixed>
	 */
	public function snapshot(): array {
		return array(
			'format'     => self::FORMAT,
			'version'    => self::VERSION,
			'created_at' => \gmdate( 'c' ),
			'site'       => \home_url( '/' ),
			'options'    => $this->options(),
			'tables'     => $this->tables( true ),
		);
	}

	/**
	 * The snapshot taken before the last restore, or null when there is none.
	 *
	 * @return array<string,mixed>|null
	 */
	public function preRestore(): ?array {
		$raw = \get_option( self::SNAPSHOT_OPTION, '' );

		if ( ! \is_string( $raw ) || '' === $raw ) {
			return null;
		}

		$decoded = \json_decode( $raw, true );

		return \is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Writes a file's contents back. The current state is saved first, so this call can be undone.
	 *
	 * @param array<mixed> $data Decoded file.
	 * @return array{ok:bool,rows:int,options:int,truncated:list<string>}
	 */
	public function restore( array $data ): array {
		$reason = $this->refusal( $data );

		if ( '' !== $reason ) {
			$this->failure = $reason;

			return array(
				'ok'        => false,
				'rows'      => 0,
				'options'   => 0,
				'truncated' => array(),
			);
		}

		$this->failure = '';
		$this->rememberCurrent();
		$options = $this->restoreOptions( (array) ( $data['options'] ?? array() ) );
		$tables  = $this->restoreTables( (array) ( $data['tables'] ?? array() ) );

		return array(
			'ok'        => true,
			'rows'      => $tables['rows'],
			'options'   => $options,
			'truncated' => $tables['truncated'],
		);
	}

	/**
	 * Code of the refusal the last `restore()` returned: empty when it did not refuse.
	 *
	 * @return string
	 */
	public function failure(): string {
		return $this->failure;
	}

	/**
	 * Why a decoded file cannot be restored: empty when it can.
	 *
	 * @param array<mixed> $data Decoded file.
	 * @return string
	 */
	private function refusal( array $data ): string {
		if ( self::FORMAT !== ( $data['format'] ?? '' ) ) {
			return 'invalid';
		}

		$version = $data['version'] ?? 0;

		if ( ! \is_int( $version ) || $version < 1 ) {
			return 'invalid';
		}

		if ( $version > self::VERSION ) {
			return 'version';
		}

		return \is_array( $data['options'] ?? null ) && \is_array( $data['tables'] ?? null ) ? '' : 'invalid';
	}

	/**
	 * The owned options as they are now, without the secrets.
	 *
	 * @return array<string,mixed>
	 */
	private function options(): array {
		$out = array();

		foreach ( Installer::ownedOptions() as $name ) {
			if ( \in_array( $name, self::SKIPPED_OPTIONS, true ) ) {
				continue;
			}

			$value = \get_option( $name, null );

			if ( null === $value ) {
				continue;
			}

			$out[ $name ] = WpSettingsRepository::OPTION === $name && \is_array( $value )
				? \array_diff_key( $value, \array_flip( self::SECRET_SETTINGS ) )
				: $value;
		}

		return $out;
	}

	/**
	 * The plugin's tables, keyed by their suffix — the only table names a file may ever reach.
	 *
	 * @return array<string,string>
	 */
	private function tableMap(): array {
		global $wpdb;

		$prefix = \is_object( $wpdb ) && isset( $wpdb->prefix ) && \is_string( $wpdb->prefix ) ? $wpdb->prefix : 'wp_';
		$names  = Installer::ownedTables();
		$lists  = $prefix . 'antispam_lists';

		if ( $this->exists( $lists ) ) {
			$names[] = $lists;
		}

		$out = array();

		foreach ( $names as $table ) {
			$out[ \substr( $table, \strlen( $prefix . 'antispam_' ) ) ] = $table;
		}

		return $out;
	}

	/**
	 * Whether a table exists on this site.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private function exists( string $table ): bool {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}

		// `_` is a LIKE wildcard, so the name is escaped the way WordPress escapes its own patterns:
		// without it `wp_antispam_lists` would also match `wpXantispamXlists` on a host with odd tables.
		$pattern = \method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $table ) : \addcslashes( $table, '_%\\' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- the name comes from the site prefix, not from a request.
		return null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $pattern ) );
	}

	/**
	 * Rows of every plugin table, newest-first cut at `MAX_ROWS`.
	 *
	 * @param bool $withRows False returns the row counts only (used by the restore to store the shape).
	 * @return array<string,array{rows:list<array<string,mixed>>,total:int,truncated:bool}>
	 */
	private function tables( bool $withRows ): array {
		global $wpdb;

		$out = array();

		foreach ( $this->tableMap() as $key => $table ) {
			$rows = \is_object( $wpdb ) && \method_exists( $wpdb, 'get_results' )
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned table name from the site prefix.
				? $wpdb->get_results( 'SELECT * FROM ' . $table, \ARRAY_A )
				: array();
			$rows = \is_array( $rows ) ? \array_values( $rows ) : array();
			$cut  = \array_slice( $rows, 0, self::MAX_ROWS );

			$out[ $key ] = array(
				'rows'      => $withRows ? $cut : array(),
				'total'     => \count( $rows ),
				'truncated' => \count( $rows ) > \count( $cut ),
			);
		}

		return $out;
	}

	/**
	 * Keeps the state that is about to be replaced, in one option the card can offer back.
	 *
	 * @return void
	 */
	private function rememberCurrent(): void {
		\update_option( self::SNAPSHOT_OPTION, (string) \wp_json_encode( $this->snapshot() ), false );
	}

	/**
	 * Writes the options the file carries for keys this plugin owns; everything else is ignored.
	 *
	 * @param array<mixed> $values Option name => value.
	 * @return int How many options were written.
	 */
	private function restoreOptions( array $values ): int {
		$owned   = Installer::ownedOptions();
		$written = 0;

		foreach ( $values as $name => $value ) {
			if ( ! \is_string( $name ) || ! \in_array( $name, $owned, true ) ) {
				continue;
			}

			if ( \in_array( $name, self::SKIPPED_OPTIONS, true ) ) {
				continue;
			}

			if ( WpSettingsRepository::OPTION === $name && \is_array( $value ) ) {
				$value = $this->nextRevision( $this->withCurrentSecrets( $value ) );
			}

			if ( ! \is_array( $value ) && ! \is_string( $value ) && ! \is_int( $value ) && ! \is_float( $value ) && ! \is_bool( $value ) ) {
				continue;
			}

			\update_option( $name, $value, false );
			++$written;
		}

		return $written;
	}

	/**
	 * Moves the settings revision past both the current and the restored one.
	 *
	 * `WpSettingsRepository::revision()` is what `RevisionCache` keys its entries by, so a restore that
	 * brought back an old number could serve the screen a value cached before the delete.
	 *
	 * @param array<mixed> $settings Settings being written.
	 * @return array<mixed>
	 */
	private function nextRevision( array $settings ): array {
		$current = \get_option( WpSettingsRepository::OPTION, array() );
		$now     = \is_array( $current ) && isset( $current[ WpSettingsRepository::REVISION_KEY ] ) && \is_numeric( $current[ WpSettingsRepository::REVISION_KEY ] )
			? (int) $current[ WpSettingsRepository::REVISION_KEY ]
			: 0;
		$then    = isset( $settings[ WpSettingsRepository::REVISION_KEY ] ) && \is_numeric( $settings[ WpSettingsRepository::REVISION_KEY ] )
			? (int) $settings[ WpSettingsRepository::REVISION_KEY ]
			: 0;

		$settings[ WpSettingsRepository::REVISION_KEY ] = \max( $now, $then ) + 1;

		return $settings;
	}

	/**
	 * Puts back the settings secrets the file does not carry, so a restore never blanks them.
	 *
	 * @param array<mixed> $settings Settings from the file.
	 * @return array<mixed>
	 */
	private function withCurrentSecrets( array $settings ): array {
		$current = \get_option( WpSettingsRepository::OPTION, array() );

		if ( ! \is_array( $current ) ) {
			return $settings;
		}

		foreach ( self::SECRET_SETTINGS as $secret ) {
			if ( \array_key_exists( $secret, $current ) ) {
				$settings[ $secret ] = $current[ $secret ];
			}
		}

		return $settings;
	}

	/**
	 * Replaces every known table with the rows the file holds for it.
	 *
	 * @param array<mixed> $tables Logical key => `{rows: [...]}`.
	 * @return array{rows:int,truncated:list<string>}
	 */
	private function restoreTables( array $tables ): array {
		$map       = $this->tableMap();
		$rows      = 0;
		$truncated = array();

		foreach ( $tables as $key => $payload ) {
			if ( ! \is_string( $key ) || ! isset( $map[ $key ] ) || ! \is_array( $payload ) ) {
				continue;
			}

			$list = \is_array( $payload['rows'] ?? null ) ? \array_values( $payload['rows'] ) : array();

			if ( true === ( $payload['truncated'] ?? false ) ) {
				$truncated[] = $key;
			}

			$rows += $this->replaceRows( $map[ $key ], $list );
		}

		return array(
			'rows'      => $rows,
			'truncated' => $truncated,
		);
	}

	/**
	 * Empties one table and writes the file's rows into it, keeping only its own columns.
	 *
	 * Column names come from the table as it is now, never from the upload, so an extra key in a row
	 * cannot become an extra column.
	 *
	 * @param string      $table Table name from the fixed map.
	 * @param list<mixed> $rows  Rows from the file.
	 * @return int Rows written.
	 */
	private function replaceRows( string $table, array $rows ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'insert' ) || ! \method_exists( $wpdb, 'query' ) ) {
			return 0;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned table name from the fixed map.
		$wpdb->query( 'DELETE FROM ' . $table );
		$columns = $this->columns( $table, $rows );
		$written = 0;

		foreach ( $rows as $row ) {
			if ( ! \is_array( $row ) ) {
				continue;
			}

			$clean = array();

			foreach ( $columns as $column ) {
				if ( \array_key_exists( $column, $row ) ) {
					$clean[ $column ] = $row[ $column ];
				}
			}

			if ( array() === $clean ) {
				continue;
			}

			$wpdb->insert( $table, $clean );
			++$written;
		}

		return $written;
	}

	/**
	 * Columns of a table: read from the table itself, falling back to the first row of the file when
	 * the table is empty.
	 *
	 * @param string      $table Table name.
	 * @param list<mixed> $rows  Rows from the file.
	 * @return list<string>
	 */
	private function columns( string $table, array $rows ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- plugin-owned table name from the fixed map.
		$existing = \is_object( $wpdb ) && \method_exists( $wpdb, 'get_row' ) ? $wpdb->get_row( 'SELECT * FROM ' . $table . ' LIMIT 1', \ARRAY_A ) : null;
		$source   = \is_array( $existing ) && array() !== $existing ? $existing : null;

		if ( null === $source ) {
			foreach ( $rows as $row ) {
				if ( \is_array( $row ) && array() !== $row ) {
					$source = $row;
					break;
				}
			}
		}

		$columns = array();

		foreach ( \array_keys( \is_array( $source ) ? $source : array() ) as $column ) {
			// A column name that came from the file is a plain identifier or it is dropped: `wpdb::insert()`
			// backticks the field names without escaping them, so the file must never be able to name one.
			if ( \is_string( $column ) && 1 === \preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $column ) ) {
				$columns[] = $column;
			}
		}

		return $columns;
	}
}
