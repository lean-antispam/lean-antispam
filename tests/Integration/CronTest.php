<?php
/**
 * T6.14–T6.17: cron on a real WordPress — one event per hook, a lock that actually excludes a second
 * run, and a stale lock that cannot block the site forever.
 *
 * The unit suite exercises `Cron` against mocked option functions, which cannot answer the questions
 * that matter here: does `wp_schedule_event()` really dedupe, does `add_option()` really refuse the
 * second caller, and does a lock take the job down with it.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Cron;
use AntiSpam\Tests\Support\FrozenClock;

/**
 * Scheduler and lock behaviour on the real cron array.
 */
final class CronTest extends WordPressTestCase {

	/**
	 * Frozen clock, so the lock TTL is a fact instead of a wait.
	 *
	 * @var FrozenClock|null
	 */
	private ?FrozenClock $clock = null;

	/**
	 * Builds the clock.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->clock = new FrozenClock();
	}

	/**
	 * Clock shared by the limiters in a test.
	 *
	 * @return FrozenClock
	 */
	private function clock(): FrozenClock {
		return $this->clock ??= new FrozenClock();
	}

	/**
	 * Number of scheduled events for one hook in the real cron array.
	 *
	 * @param string $hook Hook name.
	 * @return int
	 */
	private function events( string $hook ): int {
		$count = 0;

		foreach ( \_get_cron_array() as $hooks ) {
			$count += isset( $hooks[ $hook ] ) ? \count( (array) $hooks[ $hook ] ) : 0;
		}

		return $count;
	}

	/**
	 * Activation schedules both jobs once, and a second call adds nothing (T6.14).
	 *
	 * @return void
	 */
	public function test_schedule_is_idempotent(): void {
		$cron = new Cron( $this->clock() );

		$cron->schedule();

		self::assertSame( 1, $this->events( Cron::HOOK_DATASETS ), 'the dataset refresh was not scheduled exactly once' );
		self::assertSame( 1, $this->events( Cron::HOOK_PURGE ), 'the retention purge was not scheduled exactly once' );

		$cron->schedule();

		self::assertSame( 1, $this->events( Cron::HOOK_DATASETS ), 'a second schedule() duplicated the dataset refresh' );
		self::assertSame( 1, $this->events( Cron::HOOK_PURGE ), 'a second schedule() duplicated the retention purge' );
	}

	/**
	 * Deactivation unschedules both jobs and drops their locks (T6.15).
	 *
	 * @return void
	 */
	public function test_unschedule_clears_events_and_locks(): void {
		$cron = new Cron( $this->clock() );

		$cron->schedule();
		\add_option( Cron::LOCK_PREFIX . Cron::HOOK_DATASETS, $this->clock()->now()->getTimestamp(), '', false );

		$cron->unschedule();

		self::assertSame( 0, $this->events( Cron::HOOK_DATASETS ) );
		self::assertSame( 0, $this->events( Cron::HOOK_PURGE ) );
		self::assertFalse( \get_option( Cron::LOCK_PREFIX . Cron::HOOK_DATASETS, false ), 'unschedule() left the lock behind' );
	}

	/**
	 * A second run of the same job is refused while the first one holds the lock (T6.16).
	 *
	 * This is the property that keeps two overlapping requests from refreshing the datasets twice.
	 *
	 * @return void
	 */
	public function test_the_lock_makes_the_second_run_a_no_op(): void {
		$cron    = new Cron( $this->clock() );
		$nested  = null;
		$running = null;

		$ran = $cron->run(
			Cron::HOOK_DATASETS,
			function () use ( $cron, &$nested, &$running ): void {
				$running = $cron->isRunning( Cron::HOOK_DATASETS );
				$nested  = $cron->run( Cron::HOOK_DATASETS, static fn (): bool => true );
			}
		);

		self::assertTrue( $ran, 'the job did not run at all' );
		self::assertTrue( $running, 'isRunning() was false while the job held the lock' );
		self::assertFalse( $nested, 'a nested run of the same job was allowed through' );
		self::assertFalse( $cron->isRunning( Cron::HOOK_DATASETS ), 'the lock was not released after the job' );
	}

	/**
	 * A lock left behind by a crashed run expires instead of blocking the job forever (T6.17).
	 *
	 * @return void
	 */
	public function test_a_stale_lock_expires_after_the_ttl(): void {
		$cron = new Cron( $this->clock(), 900 );
		$hook = Cron::HOOK_PURGE;

		self::assertTrue(
			$cron->run( $hook, static fn (): bool => true ),
			'the first run did not take the lock'
		);

		// Simulate a crash: the lock stays, the job did not release it.
		\update_option( Cron::LOCK_PREFIX . $hook, $this->clock()->now()->getTimestamp() - 901, false );

		self::assertFalse( $cron->isRunning( $hook ), 'a lock older than the TTL still counts as running' );
		self::assertFalse( \get_option( Cron::LOCK_PREFIX . $hook, false ), 'the stale lock was not removed' );

		self::assertTrue(
			$cron->run( $hook, static fn (): bool => true ),
			'the job could not run again after the stale lock expired'
		);
	}
}
