<?php
/**
 * Port: typed settings storage.
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;

/**
 * `get()` always returns a value: the key's default when nothing was stored. Never null.
 */
interface SettingsRepositoryInterface {

	/**
	 * Reads a setting.
	 *
	 * @param SettingKey $key Setting.
	 * @return SettingValue
	 */
	public function get( SettingKey $key ): SettingValue;

	/**
	 * Writes a setting.
	 *
	 * @param SettingKey   $key Setting.
	 * @param SettingValue $value Value.
	 * @return void
	 */
	public function set( SettingKey $key, SettingValue $value ): void;

	/**
	 * Monotonic write counter used to invalidate caches.
	 *
	 * @return int
	 */
	public function revision(): int;
}
