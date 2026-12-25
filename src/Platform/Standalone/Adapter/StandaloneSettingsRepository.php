<?php
/**
 * Settings storage for hosts without a database: one JSON file, typed accessors, monotonic revision.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use RuntimeException;

/**
 * A standalone host may have no database at all, so the whole settings set is one file written
 * through a temporary file + `rename()`: a save either replaces the file or leaves it untouched,
 * never half-written. Values are stored as strings and cast back through the key's default kind,
 * exactly like the WordPress adapter, so a port consumer cannot tell the two apart (T5).
 */
final class StandaloneSettingsRepository implements SettingsRepositoryInterface {

	/**
	 * Key holding the write counter inside the file.
	 */
	public const REVISION_KEY = '_revision';

	/**
	 * Parsed file contents, loaded once per instance.
	 *
	 * @var array<string,string>|null
	 */
	private ?array $values = null;

	/**
	 * Builds the repository.
	 *
	 * @param string $path Path of the JSON settings file.
	 */
	public function __construct( private readonly string $path ) {
	}

	/**
	 * Reads a setting, falling back to its default.
	 *
	 * @param SettingKey $key Setting.
	 * @return SettingValue
	 */
	public function get( SettingKey $key ): SettingValue {
		$raw = $this->values()[ $key->value ] ?? null;

		if ( \is_string( $raw ) ) {
			return self::cast( $key, $raw );
		}

		return $key->defaultValue();
	}

	/**
	 * Writes a setting and bumps the revision.
	 *
	 * @param SettingKey   $key Setting.
	 * @param SettingValue $value Value.
	 * @return void
	 *
	 * @throws RuntimeException When the file cannot be replaced.
	 */
	public function set( SettingKey $key, SettingValue $value ): void {
		$values                       = $this->values();
		$values[ $key->value ]        = $value->asString();
		$values[ self::REVISION_KEY ] = (string) ( $this->revision() + 1 );

		$this->persist( $values );
	}

	/**
	 * Monotonic write counter used to invalidate caches.
	 *
	 * @return int
	 */
	public function revision(): int {
		$revision = $this->values()[ self::REVISION_KEY ] ?? '0';

		return \is_numeric( $revision ) ? (int) $revision : 0;
	}

	/**
	 * Current contents of the file, or an empty set when it does not exist yet.
	 *
	 * @return array<string,string>
	 */
	private function values(): array {
		if ( null !== $this->values ) {
			return $this->values;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- this adapter runs where wp_remote_get() does not exist (T1.2).
		$this->values = \is_readable( $this->path ) ? self::decode( (string) \file_get_contents( $this->path ) ) : array();

		return $this->values;
	}

	/**
	 * Replaces the file atomically and remembers the new contents.
	 *
	 * @param array<string,string> $values Stored set.
	 * @return void
	 *
	 * @throws RuntimeException When the write or the rename fails.
	 */
	private function persist( array $values ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- wp_json_encode() is a WordPress function; standalone hosts have no WP (T1.2).
		$encoded = \json_encode( $values, \JSON_UNESCAPED_SLASHES | \JSON_PRETTY_PRINT );

		if ( ! \is_string( $encoded ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages go to a log, never to HTML, and this file must stay free of WordPress escaping functions (T1.1/T1.2).
			throw new RuntimeException( 'Cannot encode settings for ' . $this->path . '.' );
		}

		$temporary = $this->path . '.tmp';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP_Filesystem ships with WordPress only; this adapter must stay WP-free (T1.2).
		if ( false === \file_put_contents( $temporary, $encoded, \LOCK_EX ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages go to a log, never to HTML, and this file must stay free of WordPress escaping functions (T1.1/T1.2).
			throw new RuntimeException( 'Cannot write settings to ' . $temporary . '.' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- atomic replace without WP_Filesystem; see the file header (T1.2).
		if ( ! \rename( $temporary, $this->path ) ) {
			// The temporary file stays behind on purpose: the next save overwrites it, and cleaning it
			// up here would need error suppression, which the arch tests forbid.
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception messages go to a log, never to HTML, and this file must stay free of WordPress escaping functions (T1.1/T1.2).
			throw new RuntimeException( 'Cannot replace settings file ' . $this->path . '.' );
		}

		$this->values = $values;
	}

	/**
	 * Decodes the stored JSON, ignoring anything that is not a scalar setting.
	 *
	 * @param string $raw File contents.
	 * @return array<string,string>
	 */
	private static function decode( string $raw ): array {
		$decoded = \json_decode( $raw, true );
		$values  = array();

		if ( ! \is_array( $decoded ) ) {
			return $values;
		}

		foreach ( $decoded as $name => $stored ) {
			if ( ! \is_string( $name ) ) {
				continue;
			}

			if ( \is_bool( $stored ) ) {
				$values[ $name ] = $stored ? '1' : '0';

				continue;
			}

			if ( \is_int( $stored ) || \is_string( $stored ) ) {
				$values[ $name ] = (string) $stored;
			}
		}

		return $values;
	}

	/**
	 * Restores the type the key expects, so the port never silently changes a value's kind.
	 *
	 * @param SettingKey $key Setting.
	 * @param string     $raw Stored string.
	 * @return SettingValue
	 */
	private static function cast( SettingKey $key, string $raw ): SettingValue {
		return match ( $key->defaultValue()->kind() ) {
			'int'   => SettingValue::fromInt( (int) $raw ),
			'bool'  => SettingValue::fromBool( '1' === $raw || 'true' === $raw ),
			default => SettingValue::fromString( $raw ),
		};
	}
}
