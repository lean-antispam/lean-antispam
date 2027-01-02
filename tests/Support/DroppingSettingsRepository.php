<?php
/**
 * Test double: a settings store that silently drops writes for one key (ADR-099).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;

/**
 * This is the failure the importer exists for: a write that reports success and does not take — a
 * read-only option row, a filter that clamps the value, a cache that answers with the old one. The
 * importer must notice by reading back and must undo everything, so the test needs a store that lies.
 */
final class DroppingSettingsRepository implements SettingsRepositoryInterface {

	/**
	 * Builds the fake.
	 *
	 * @param SettingsRepositoryInterface $inner Store that actually keeps values.
	 * @param string                      $droppedSlug Setting slug whose writes are ignored.
	 */
	public function __construct(
		private readonly SettingsRepositoryInterface $inner,
		private readonly string $droppedSlug
	) {
	}

	/**
	 * Reads through to the inner store.
	 *
	 * @param SettingKey $key Setting.
	 * @return SettingValue
	 */
	public function get( SettingKey $key ): SettingValue {
		return $this->inner->get( $key );
	}

	/**
	 * Ignores writes for the dropped key — the lie under test.
	 *
	 * @param SettingKey   $key Setting.
	 * @param SettingValue $value Value.
	 * @return void
	 */
	public function set( SettingKey $key, SettingValue $value ): void {
		if ( $key->value === $this->droppedSlug ) {
			return;
		}

		$this->inner->set( $key, $value );
	}

	/**
	 * Revision of the inner store.
	 *
	 * @return int
	 */
	public function revision(): int {
		return $this->inner->revision();
	}
}
