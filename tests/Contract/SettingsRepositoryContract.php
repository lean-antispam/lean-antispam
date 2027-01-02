<?php
/**
 * Contract every SettingsRepository implementation must satisfy (docs/TESTING.md T5).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * LSP proof: the same expectations run against every adapter, so Core code cannot tell them apart.
 */
abstract class SettingsRepositoryContract extends WordPressTestCase {

	/**
	 * Builds a fresh repository.
	 *
	 * @return SettingsRepositoryInterface
	 */
	abstract protected function repository(): SettingsRepositoryInterface;

	/**
	 * Unset keys return the documented default, never null.
	 *
	 * @return void
	 */
	public function test_get_returns_defaults(): void {
		$repository = $this->repository();

		self::assertSame( 'fail_open', $repository->get( SettingKey::FailMode )->asString() );
		self::assertSame( 70, $repository->get( SettingKey::ThresholdBlock )->asInt() );
		self::assertSame( 800, $repository->get( SettingKey::RemoteTimeoutMs )->asInt() );
	}

	/**
	 * Values round-trip with their kind preserved.
	 *
	 * @return void
	 */
	public function test_set_then_get_round_trips(): void {
		$repository = $this->repository();

		$repository->set( SettingKey::ThresholdBlock, SettingValue::fromInt( 88 ) );
		$repository->set( SettingKey::FailMode, SettingValue::fromString( 'fail_closed' ) );

		self::assertSame( 88, $repository->get( SettingKey::ThresholdBlock )->asInt() );
		self::assertSame( 'int', $repository->get( SettingKey::ThresholdBlock )->kind() );
		self::assertSame( 'fail_closed', $repository->get( SettingKey::FailMode )->asString() );
	}

	/**
	 * The revision counter is monotonic and only moves on writes.
	 *
	 * @return void
	 */
	public function test_revision_increments_on_write(): void {
		$repository = $this->repository();
		$initial    = $repository->revision();

		self::assertSame( $initial, $repository->revision() );

		$repository->set( SettingKey::ThresholdReview, SettingValue::fromInt( 55 ) );

		self::assertSame( $initial + 1, $repository->revision() );

		$repository->set( SettingKey::ThresholdReview, SettingValue::fromInt( 56 ) );

		self::assertSame( $initial + 2, $repository->revision() );
	}
}
