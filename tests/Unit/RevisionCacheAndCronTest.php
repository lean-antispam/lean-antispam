<?php
/**
 * Tests for the settings-revision cache and cron locking (T9.6, T9.13).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\RevisionCache;
use AntiSpam\Platform\WordPress\Cron;
use AntiSpam\Shared\InMemoryCache;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * A cache that outlives a settings change is a cache that lies; a cron without a lock stampedes.
 */
final class RevisionCacheAndCronTest extends WordPressTestCase {

	/**
	 * Cached values survive reads but disappear when settings change.
	 *
	 * @return void
	 */
	public function test_cache_is_invalidated_by_settings_write(): void {
		$clock    = new FrozenClock();
		$settings = new InMemorySettingsRepository();
		$cache    = new RevisionCache( new InMemoryCache( $clock ), $settings );

		$cache->set( 'reputation:1', 'value', 3600 );

		self::assertSame( 'value', $cache->get( 'reputation:1' ) );
		self::assertTrue( $cache->has( 'reputation:1' ) );

		$settings->set( SettingKey::ThresholdBlock, SettingValue::fromInt( 71 ) );

		self::assertNull( $cache->get( 'reputation:1' ) );
		self::assertFalse( $cache->has( 'reputation:1' ) );
	}

	/**
	 * Multi-value helpers respect the same namespacing.
	 *
	 * @return void
	 */
	public function test_multi_value_helpers(): void {
		$settings = new InMemorySettingsRepository();
		$cache    = new RevisionCache( new InMemoryCache( new FrozenClock() ), $settings );

		$cache->setMultiple(
			array(
				'a' => 1,
				'b' => 2,
			)
		);

		self::assertSame(
			array(
				'a' => 1,
				'b' => 2,
			),
			$cache->getMultiple( array( 'a', 'b' ) )
		);

		$cache->deleteMultiple( array( 'a', 'b' ) );

		self::assertSame(
			array(
				'a' => null,
				'b' => null,
			),
			$cache->getMultiple( array( 'a', 'b' ) )
		);
	}

	/**
	 * Scheduling is idempotent: only missing hooks are added.
	 *
	 * @return void
	 */
	public function test_schedule_is_idempotent(): void {
		$clock = new FrozenClock();

		Functions\expect( 'wp_schedule_event' )->once()->with( \Mockery::type( 'int' ), 'daily', Cron::HOOK_DATASETS );

		Functions\when( 'wp_next_scheduled' )->alias(
			static fn ( string $hook ) => Cron::HOOK_DATASETS === $hook ? false : \time()
		);

		( new Cron( $clock ) )->schedule();

		self::assertTrue( true );
	}

	/**
	 * A job runs once, releases its lock and refuses a concurrent run.
	 *
	 * @return void
	 */
	public function test_run_takes_and_releases_the_lock(): void {
		$clock = new FrozenClock();
		$cron  = new Cron( $clock );
		$ran   = 0;

		self::assertTrue(
			$cron->run(
				Cron::HOOK_PURGE,
				static function () use ( &$ran ): void {
					++$ran;
				}
			)
		);
		self::assertSame( 1, $ran );
		self::assertFalse( $cron->isRunning( Cron::HOOK_PURGE ) );

		// Simulate a concurrent holder.
		$this->options()->set( Cron::LOCK_PREFIX . Cron::HOOK_PURGE, $clock->now()->getTimestamp() );

		self::assertFalse(
			$cron->run(
				Cron::HOOK_PURGE,
				static function () use ( &$ran ): void {
					++$ran;
				}
			)
		);
		self::assertSame( 1, $ran );
	}

	/**
	 * A stale lock is ignored so a crashed run cannot block the job forever.
	 *
	 * @return void
	 */
	public function test_stale_lock_is_released(): void {
		$clock = new FrozenClock();
		$cron  = new Cron( $clock, 60 );

		$this->options()->set( Cron::LOCK_PREFIX . Cron::HOOK_PURGE, $clock->now()->getTimestamp() );

		self::assertTrue( $cron->isRunning( Cron::HOOK_PURGE ) );

		$clock->advance( 61 );

		self::assertFalse( $cron->isRunning( Cron::HOOK_PURGE ) );
		self::assertFalse( $this->options()->has( Cron::LOCK_PREFIX . Cron::HOOK_PURGE ) );
	}

	/**
	 * Unschedule clears jobs and locks.
	 *
	 * @return void
	 */
	public function test_unschedule_clears_locks(): void {
		$this->options()->set( Cron::LOCK_PREFIX . Cron::HOOK_DATASETS, 123 );
		Functions\expect( 'wp_clear_scheduled_hook' )->twice();

		( new Cron( new FrozenClock() ) )->unschedule();

		self::assertFalse( $this->options()->has( Cron::LOCK_PREFIX . Cron::HOOK_DATASETS ) );
	}
}
