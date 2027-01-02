<?php
/**
 * T13 — the 14-day trial: one attempt, Agency extras, and a key always wins (ADR-064).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Pro\TrialPolicy;
use AntiSpam\Pro\WpLicenseProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The trial must be generous while it runs, honest when it ends, and impossible to restart.
 */
final class TrialTest extends WordPressTestCase {

	/**
	 * Starts the trial and moves the clock.
	 *
	 * @param int $advanceSeconds Seconds to advance after starting.
	 * @return TrialPolicy
	 */
	private function trial( int $advanceSeconds = 0 ): TrialPolicy {
		$clock  = new FrozenClock();
		$policy = new TrialPolicy( $clock );

		$policy->start();
		$clock->advance( $advanceSeconds );

		return $policy;
	}

	/**
	 * Without a trial nothing changes: Free, and that is not an error.
	 *
	 * @return void
	 */
	public function test_no_trial_means_free(): void {
		$policy = new TrialPolicy( new FrozenClock() );

		self::assertNull( $policy->startedAt() );
		self::assertFalse( $policy->isActive() );
		self::assertFalse( $policy->isOver() );
		self::assertSame( 0, $policy->daysLeft() );
	}

	/**
	 * The trial runs for exactly 14 days.
	 *
	 * @return void
	 */
	public function test_the_trial_lasts_fourteen_days(): void {
		$lastDay = $this->trial( ( TrialPolicy::DAYS * \DAY_IN_SECONDS ) - 1 );

		self::assertTrue( $lastDay->isActive() );
		self::assertFalse( $lastDay->isOver() );
		self::assertSame( 1, $lastDay->daysLeft() );

		$firstSecondAfter = $this->trial( TrialPolicy::DAYS * \DAY_IN_SECONDS );

		self::assertFalse( $firstSecondAfter->isActive() );
		self::assertTrue( $firstSecondAfter->isOver() );
		self::assertSame( 0, $firstSecondAfter->daysLeft() );
	}

	/**
	 * A site cannot farm trials: the start timestamp is written once.
	 *
	 * @return void
	 */
	public function test_the_trial_can_only_be_started_once(): void {
		$clock  = new FrozenClock();
		$policy = new TrialPolicy( $clock );

		$policy->start();
		$started = $policy->startedAt();
		$clock->advance( 20 * \DAY_IN_SECONDS );
		$policy->start();

		self::assertSame( $started, $policy->startedAt(), 'A second click must not restart the trial.' );
		self::assertTrue( $policy->isOver() );
	}

	/**
	 * While the trial runs, the entitlement is the top plan — every extra, no card.
	 *
	 * @return void
	 */
	public function test_an_active_trial_grants_the_top_plan(): void {
		$provider    = new WpLicenseProvider( new FrozenClock(), 'a-public-key', $this->trial() );
		$entitlement = $provider->entitlement();

		self::assertSame( Plan::Agency, $entitlement->plan() );
		self::assertSame( LicenseStatus::Trial, $entitlement->status() );
		self::assertTrue( $entitlement->isEntitled() );
	}

	/**
	 * When it ends, the site is Free again and the screen explains why.
	 *
	 * @return void
	 */
	public function test_an_expired_trial_falls_back_to_free(): void {
		$clock  = new FrozenClock();
		$policy = new TrialPolicy( $clock );
		$policy->start();
		$clock->advance( 15 * \DAY_IN_SECONDS );

		$entitlement = ( new WpLicenseProvider( $clock, 'a-public-key', $policy ) )->entitlement();

		self::assertSame( Plan::Free, $entitlement->plan() );
		self::assertSame( LicenseStatus::Missing, $entitlement->status() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}

	/**
	 * A stored key decides, even when it is invalid: a broken key must not silently become a trial.
	 *
	 * @return void
	 */
	public function test_a_stored_key_beats_the_trial(): void {
		$this->options()->set( WpLicenseProvider::OPTION, 'LA1.not-a-real-key' );

		$entitlement = ( new WpLicenseProvider( new FrozenClock(), 'a-public-key', $this->trial() ) )->entitlement();

		self::assertSame( LicenseStatus::Invalid, $entitlement->status() );
		self::assertSame( Plan::Free, $entitlement->effectivePlan() );
	}
}
