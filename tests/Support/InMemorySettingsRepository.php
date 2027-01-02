<?php
/**
 * Test double: in-memory settings repository.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;

/**
 * Mirrors the contract: `get()` always returns the key default, never null.
 */
final class InMemorySettingsRepository implements SettingsRepositoryInterface {

	/**
	 * Stored overrides.
	 *
	 * @var array<string, SettingValue>
	 */
	private array $values = array();

	/**
	 * Write counter.
	 *
	 * @var int
	 */
	private int $revision = 0;

	/**
	 * Reads a setting, falling back to its default.
	 *
	 * @param SettingKey $key Setting.
	 * @return SettingValue
	 */
	public function get( SettingKey $key ): SettingValue {
		return $this->values[ $key->value ] ?? $key->defaultValue();
	}

	/**
	 * Writes a setting and bumps the revision.
	 *
	 * @param SettingKey   $key Setting.
	 * @param SettingValue $value Value.
	 * @return void
	 */
	public function set( SettingKey $key, SettingValue $value ): void {
		$this->values[ $key->value ] = $value;
		++$this->revision;
	}

	/**
	 * Current revision.
	 *
	 * @return int
	 */
	public function revision(): int {
		return $this->revision;
	}
}
