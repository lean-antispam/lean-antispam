<?php
/**
 * Cron scheduling with a cross-request lock (T9.13).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress;

use Psr\Clock\ClockInterface;

/**
 * `wp_schedule_event` can fire the same event twice on busy sites, so every job takes a lock
 * and gives up (without error) when another run holds it.
 */
final class Cron {

	/**
	 * Hook refreshing datasets.
	 */
	public const HOOK_DATASETS = 'antispam_refresh_datasets';

	/**
	 * Hook purging old rows.
	 */
	public const HOOK_PURGE = 'antispam_purge_retention';

	/**
	 * Lock option prefix.
	 */
	public const LOCK_PREFIX = 'antispam_lock_';

	/**
	 * Recurrence every install gets: the behaviour 1.2 shipped (ADR-063).
	 */
	public const RECURRENCE_DEFAULT = 'daily';

	/**
	 * Recurrence a plan with `Feature::PriorityDatasetRefresh` gets.
	 */
	public const RECURRENCE_PRIORITY = 'hourly';

	/**
	 * Builds the scheduler.
	 *
	 * @param ClockInterface $clock Injected clock.
	 * @param int            $lockTtlSeconds Lock lifetime, so a crashed run cannot block forever.
	 */
	public function __construct(
		private readonly ClockInterface $clock,
		private readonly int $lockTtlSeconds = 900
	) {
	}

	/**
	 * Schedules both recurring jobs once.
	 *
	 * @param string $datasetsRecurrence Recurrence for the dataset job.
	 * @return void
	 */
	public function schedule( string $datasetsRecurrence = self::RECURRENCE_DEFAULT ): void {
		foreach ( array(
			self::HOOK_DATASETS => $datasetsRecurrence,
			self::HOOK_PURGE    => self::RECURRENCE_DEFAULT,
		) as $hook => $recurrence ) {
			if ( false !== \wp_next_scheduled( $hook ) ) {
				continue;
			}

			\wp_schedule_event( \time() + \HOUR_IN_SECONDS, $recurrence, $hook );
		}
	}

	/**
	 * Moves the dataset job to another recurrence — licence installed, upgraded or expired.
	 *
	 * `schedule()` deliberately skips jobs that already exist, so a changed licence would otherwise
	 * keep the old cadence forever (ADR-063).
	 *
	 * @param string $datasetsRecurrence Target recurrence.
	 * @return void
	 */
	public function reschedule( string $datasetsRecurrence ): void {
		\wp_clear_scheduled_hook( self::HOOK_DATASETS );
		\delete_option( self::LOCK_PREFIX . self::HOOK_DATASETS );
		$this->schedule( $datasetsRecurrence );
	}

	/**
	 * Unschedules every job (deactivation and uninstall).
	 *
	 * @return void
	 */
	public function unschedule(): void {
		foreach ( array( self::HOOK_DATASETS, self::HOOK_PURGE ) as $hook ) {
			\wp_clear_scheduled_hook( $hook );
			\delete_option( self::LOCK_PREFIX . $hook );
		}
	}

	/**
	 * Runs a job under a lock.
	 *
	 * @param string   $hook Job name.
	 * @param callable $job Job body.
	 * @return bool Whether the job ran.
	 */
	public function run( string $hook, callable $job ): bool {
		if ( ! $this->acquire( $hook ) ) {
			return false;
		}

		try {
			$job();
		} finally {
			$this->release( $hook );
		}

		return true;
	}

	/**
	 * Whether a job is currently running.
	 *
	 * @param string $hook Job name.
	 * @return bool
	 */
	public function isRunning( string $hook ): bool {
		$since = \get_option( self::LOCK_PREFIX . $hook, 0 );

		if ( ! \is_numeric( $since ) || 0 === (int) $since ) {
			return false;
		}

		$age = $this->clock->now()->getTimestamp() - (int) $since;

		if ( $age > $this->lockTtlSeconds ) {
			\delete_option( self::LOCK_PREFIX . $hook );

			return false;
		}

		return true;
	}

	/**
	 * Takes the lock.
	 *
	 * @param string $hook Job name.
	 * @return bool
	 */
	private function acquire( string $hook ): bool {
		if ( $this->isRunning( $hook ) ) {
			return false;
		}

		return \add_option( self::LOCK_PREFIX . $hook, $this->clock->now()->getTimestamp(), '', false );
	}

	/**
	 * Releases the lock.
	 *
	 * @param string $hook Job name.
	 * @return void
	 */
	private function release( string $hook ): void {
		\delete_option( self::LOCK_PREFIX . $hook );
	}
}
