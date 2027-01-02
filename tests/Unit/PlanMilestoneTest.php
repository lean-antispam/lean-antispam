<?php
/**
 * T13 — growth counters: trial start and plan changes, local and opt-in only (ADR-092).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\TelemetryName;
use AntiSpam\Platform\WordPress\Adapter\PlanMilestone;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTelemetry;
use AntiSpam\Pro\TrialPolicy;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * A licence key is signed and never phoned home (ADR-062), so free → paid and paid → free can only be
 * counted on the site. The promise pinned here: the count is local, it happens only after the owner
 * opted in, and a fresh install never reports a "change" it did not have.
 */
final class PlanMilestoneTest extends WordPressTestCase {

	/**
	 * Settings port with telemetry switched on or off, like the checkbox does.
	 *
	 * @param bool $enabled Opt-in state.
	 * @return WpSettingsRepository
	 */
	private function settings( bool $enabled = true ): WpSettingsRepository {
		$settings = new WpSettingsRepository();
		$settings->set( SettingKey::TelemetryEnabled, SettingValue::fromBool( $enabled ) );

		return $settings;
	}

	/**
	 * A site that never had a plan recorded is a starting point, not a conversion.
	 *
	 * @return void
	 */
	public function test_first_sight_records_nothing(): void {
		$settings  = $this->settings();
		$milestone = new PlanMilestone( new WpTelemetry( $settings ) );

		$milestone->observe( Entitlement::of( Plan::Solo, LicenseStatus::Active ) );

		self::assertSame( Plan::Solo->value, $milestone->seen() );
		self::assertSame( array(), ( new WpTelemetry( $settings ) )->counters() );
	}

	/**
	 * Free → paid is the conversion count, and both sides are named.
	 *
	 * @return void
	 */
	public function test_a_change_is_counted_with_both_plans(): void {
		$settings  = $this->settings();
		$telemetry = new WpTelemetry( $settings );
		$milestone = new PlanMilestone( $telemetry );

		$milestone->observe( Entitlement::free() );
		$milestone->observe( Entitlement::of( Plan::Studio, LicenseStatus::Active ) );

		self::assertSame( array( TelemetryName::PlanChanged->value => 1 ), $telemetry->counters() );
		self::assertSame( Plan::Studio->value, $milestone->seen() );
	}

	/**
	 * The same plan asked twice is one event, and paid → free is counted too (that is churn).
	 *
	 * @return void
	 */
	public function test_only_real_changes_are_counted(): void {
		$settings  = $this->settings();
		$telemetry = new WpTelemetry( $settings );
		$milestone = new PlanMilestone( $telemetry );

		$milestone->observe( Entitlement::of( Plan::Solo, LicenseStatus::Active ) );
		$milestone->observe( Entitlement::of( Plan::Solo, LicenseStatus::Active ) );

		self::assertSame( array(), $telemetry->counters() );

		$milestone->observe( Entitlement::free() );

		self::assertSame( array( TelemetryName::PlanChanged->value => 1 ), $telemetry->counters() );
	}

	/**
	 * Off by default: without the opt-in the plan is still remembered, but no counter is written.
	 *
	 * @return void
	 */
	public function test_opted_out_sites_record_nothing(): void {
		$settings  = $this->settings( false );
		$telemetry = new WpTelemetry( $settings );
		$milestone = new PlanMilestone( $telemetry );

		$milestone->observe( Entitlement::free() );
		$milestone->observe( Entitlement::of( Plan::Solo, LicenseStatus::Active ) );

		self::assertSame( array(), $telemetry->counters() );
		self::assertSame( 'unset', $this->options()->get( WpTelemetry::OPTION, 'unset' ) );
	}

	/**
	 * Starting the trial is the other half of the funnel; it is counted once because `start()` is once.
	 *
	 * @return void
	 */
	public function test_trial_start_is_counted_once(): void {
		$settings = $this->settings();
		$trial    = new TrialPolicy( new FrozenClock() );

		$trial->start();
		$trial->start();

		self::assertSame( array( TelemetryName::TrialStart->value => 1 ), ( new WpTelemetry( $settings ) )->counters() );
	}

	/**
	 * A site that never opted in cannot start counting by starting a trial.
	 *
	 * @return void
	 */
	public function test_trial_start_respects_the_opt_in(): void {
		$this->settings( false );

		( new TrialPolicy( new FrozenClock() ) )->start();

		self::assertSame( 'unset', $this->options()->get( WpTelemetry::OPTION, 'unset' ) );
	}

	/**
	 * A paid plan that fell back to Free is remembered with its moment — the licence screen's only
	 * source for "your plan is gone" (docs/PAID-NOTICES.md G3), independent of the telemetry opt-in.
	 *
	 * @return void
	 */
	public function test_a_plan_falling_back_to_free_is_remembered(): void {
		$settings  = $this->settings( false );
		$milestone = new PlanMilestone( new WpTelemetry( $settings ) );

		self::assertNull( PlanMilestone::lostAt(), 'nothing was lost yet' );

		$milestone->observe( Entitlement::of( Plan::Studio, LicenseStatus::Active ) );

		self::assertNull( PlanMilestone::lostAt(), 'a first sight is not a loss' );

		$milestone->observe( Entitlement::free() );

		self::assertNotNull( PlanMilestone::lostAt(), 'paid → free was not remembered' );
		self::assertSame( array(), ( new WpTelemetry( $settings ) )->counters(), 'counters stay opt-in' );
	}

	/**
	 * Free → paid is a conversion, not a loss: nothing is recorded for the "plan is gone" banner.
	 *
	 * @return void
	 */
	public function test_upgrading_does_not_look_like_a_loss(): void {
		$milestone = new PlanMilestone( new WpTelemetry( $this->settings() ) );

		$milestone->observe( Entitlement::free() );
		$milestone->observe( Entitlement::of( Plan::Solo, LicenseStatus::Active ) );

		self::assertNull( PlanMilestone::lostAt() );
	}
}
