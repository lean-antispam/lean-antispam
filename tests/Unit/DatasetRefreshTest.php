<?php
/**
 * T13 — the licence decides how often datasets refresh, and never less often than before (ADR-063).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Cron;
use AntiSpam\Platform\WordPress\Support\DatasetRefreshPolicy;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The first real gate: paid plans get fresher lists, Free keeps exactly the daily cadence it had.
 */
final class DatasetRefreshTest extends WordPressTestCase {

	/**
	 * Free and lapsed licences keep the daily job.
	 *
	 * @return void
	 */
	public function test_free_and_lapsed_licences_keep_the_default_cadence(): void {
		$policy = new DatasetRefreshPolicy();

		self::assertSame( Cron::RECURRENCE_DEFAULT, $policy->recurrence( Entitlement::free() ) );
		self::assertSame( Cron::RECURRENCE_DEFAULT, $policy->recurrence( Entitlement::of( Plan::Free, LicenseStatus::Active ) ) );
		self::assertSame( Cron::RECURRENCE_DEFAULT, $policy->recurrence( Entitlement::of( Plan::Agency, LicenseStatus::Expired ) ) );
		self::assertSame( Cron::RECURRENCE_DEFAULT, $policy->recurrence( Entitlement::of( Plan::Studio, LicenseStatus::Invalid ) ) );
	}

	/**
	 * Every paid plan that sells the feature gets the faster job.
	 *
	 * @return void
	 */
	public function test_paid_plans_get_the_priority_cadence(): void {
		if ( ! \AntiSpam\Tests\Support\AddonPresence::available() ) {
			self::markTestSkipped( 'the paid plan rows come from the add-on (ADR-116)' );
		}

		$policy = new DatasetRefreshPolicy();

		foreach ( array( Plan::Solo, Plan::Studio, Plan::Agency ) as $plan ) {
			self::assertSame( Cron::RECURRENCE_PRIORITY, $policy->recurrence( Entitlement::of( $plan, LicenseStatus::Active ) ), $plan->value );
			self::assertSame( Cron::RECURRENCE_PRIORITY, $policy->recurrence( Entitlement::of( $plan, LicenseStatus::Trial ) ), $plan->value . ' trial' );
		}
	}

	/**
	 * A trial is enough to refresh faster: the plan is what matters, not the payment.
	 *
	 * @return void
	 */
	public function test_the_policy_never_returns_something_slower(): void {
		$policy = new DatasetRefreshPolicy();

		foreach ( Plan::cases() as $plan ) {
			foreach ( LicenseStatus::cases() as $status ) {
				self::assertContains(
					$policy->recurrence( Entitlement::of( $plan, $status ) ),
					array( Cron::RECURRENCE_DEFAULT, Cron::RECURRENCE_PRIORITY ),
					$plan->value . ' / ' . $status->value
				);
			}
		}
	}

	/**
	 * Changing the licence moves the existing job instead of leaving the old cadence in place.
	 *
	 * `when()` is used rather than `expect()` because the base test case already stubs these WP
	 * functions; the assertions are on what the code asked for, recorded by the aliases.
	 *
	 * @return void
	 */
	public function test_reschedule_replaces_the_dataset_job(): void {
		$cleared   = array();
		$scheduled = array();
		$lock      = Cron::LOCK_PREFIX . Cron::HOOK_DATASETS;

		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function ( string $hook ) use ( &$cleared ): bool {
				$cleared[] = $hook;

				return true;
			}
		);
		Functions\when( 'wp_schedule_event' )->alias(
			static function ( int $timestamp, string $recurrence, string $hook ) use ( &$scheduled ): bool {
				unset( $timestamp );

				$scheduled[ $hook ] = $recurrence;

				return true;
			}
		);

		$this->options()->set( $lock, 1 );

		( new Cron( new SystemClock() ) )->reschedule( Cron::RECURRENCE_PRIORITY );

		self::assertSame( array( Cron::HOOK_DATASETS ), $cleared, 'The old dataset job must be cleared first.' );
		self::assertSame(
			array(
				Cron::HOOK_DATASETS => Cron::RECURRENCE_PRIORITY,
				Cron::HOOK_PURGE    => Cron::RECURRENCE_DEFAULT,
			),
			$scheduled
		);
		self::assertFalse( $this->options()->get( $lock ), 'A stale lock would block the first run of the new cadence.' );
	}

	/**
	 * Activation honours the licence it finds: hourly datasets, daily retention.
	 *
	 * @return void
	 */
	public function test_schedule_accepts_the_priority_cadence(): void {
		$scheduled = array();

		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->alias(
			static function ( int $timestamp, string $recurrence, string $hook ) use ( &$scheduled ): bool {
				unset( $timestamp );

				$scheduled[ $hook ] = $recurrence;

				return true;
			}
		);

		( new Cron( new SystemClock() ) )->schedule( Cron::RECURRENCE_PRIORITY );

		self::assertSame(
			array(
				Cron::HOOK_DATASETS => Cron::RECURRENCE_PRIORITY,
				Cron::HOOK_PURGE    => Cron::RECURRENCE_DEFAULT,
			),
			$scheduled
		);
	}
}
