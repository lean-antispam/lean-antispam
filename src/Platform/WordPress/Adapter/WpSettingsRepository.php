<?php
/**
 * WordPress settings storage: one option row, typed accessors, monotonic revision.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;

/**
 * Keys are stored under a single option so a save is one atomic write (no partial settings).
 */
final class WpSettingsRepository implements SettingsRepositoryInterface {

	/**
	 * Option name holding all settings.
	 */
	public const OPTION = 'antispam_settings';

	/**
	 * Reads a setting, falling back to its default.
	 *
	 * @param SettingKey $key Setting.
	 * @return SettingValue
	 */
	public function get( SettingKey $key ): SettingValue {
		$stored = \get_option( self::OPTION, array() );
		$values = \is_array( $stored ) ? $stored : array();
		$raw    = $values[ $key->value ] ?? null;

		if ( \is_bool( $raw ) || \is_int( $raw ) || \is_string( $raw ) ) {
			return self::cast( $key, \is_bool( $raw ) ? ( $raw ? '1' : '0' ) : (string) $raw );
		}

		return $key->defaultValue();
	}

	/**
	 * Writes a setting and bumps the revision.
	 *
	 * @param SettingKey   $key Setting.
	 * @param SettingValue $value Value.
	 * @return void
	 */
	public function set( SettingKey $key, SettingValue $value ): void {
		$stored = \get_option( self::OPTION, array() );
		$values = \is_array( $stored ) ? $stored : array();

		$values[ $key->value ]        = $value->asString();
		$values[ self::REVISION_KEY ] = $this->revision() + 1;

		\update_option( self::OPTION, $values, false );
	}

	/**
	 * Monotonic write counter used to invalidate caches.
	 *
	 * @return int
	 */
	public function revision(): int {
		$stored = \get_option( self::OPTION, array() );

		if ( ! \is_array( $stored ) || ! isset( $stored[ self::REVISION_KEY ] ) ) {
			return 0;
		}

		$revision = $stored[ self::REVISION_KEY ];

		return \is_numeric( $revision ) ? (int) $revision : 0;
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
			'int'    => SettingValue::fromInt( (int) $raw ),
			'bool'   => SettingValue::fromBool( '1' === $raw || 'true' === $raw ),
			default  => SettingValue::fromString( $raw ),
		};
	}

	/**
	 * Option key holding the revision counter.
	 */
	public const REVISION_KEY = '_revision';
}
