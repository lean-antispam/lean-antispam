<?php
/**
 * Docs/WP-UI-PLAN.md U1 — the plan badge: five states, five labels, and never "Pro" on Free.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Platform\WordPress\Support\PlanBadge;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use DateTimeImmutable;

/**
 * One badge, computed from the entitlement every gate already reads — so the heading can never say
 * something the gates disagree with.
 */
final class PlanBadgeTest extends WordPressTestCase {

	/**
	 * The five states a screen can be in, each with the sentence it must print.
	 *
	 * @return array<string,array{0:Entitlement,1:string,2:string}>
	 */
	public static function states(): array {
		$until = new DateTimeImmutable( '2027-01-31 00:00:00' );

		return array(
			'free'   => array( Entitlement::free(), 'Free plan', PlanBadge::TONE_NEUTRAL ),
			'trial'  => array( Entitlement::of( Plan::Agency, LicenseStatus::Trial ), 'Trial · 3 days left', PlanBadge::TONE_TRIAL ),
			'solo'   => array( Entitlement::of( Plan::Solo, LicenseStatus::Active, 3, $until ), 'Pro · Solo until 2027-01-31', PlanBadge::TONE_PAID ),
			'studio' => array( Entitlement::of( Plan::Studio, LicenseStatus::Active, 5, $until ), 'Pro · Studio until 2027-01-31', PlanBadge::TONE_PAID ),
			'agency' => array( Entitlement::of( Plan::Agency, LicenseStatus::Active, 10, $until ), 'Pro · Agency until 2027-01-31', PlanBadge::TONE_PAID ),
		);
	}

	/**
	 * Each state prints its own label and tone.
	 *
	 * @param Entitlement $entitlement Entitlement under test.
	 * @param string      $expected    Label the badge must print.
	 * @param string      $tone        Tone class the badge must carry.
	 * @return void
	 */
	#[\PHPUnit\Framework\Attributes\DataProvider( 'states' )]
	public function test_each_state_has_one_label( Entitlement $entitlement, string $expected, string $tone ): void {
		$badge = PlanBadge::of( $entitlement, 3 );

		self::assertSame( $expected, PlanBadge::text( $badge, new WpTranslator() ) );
		self::assertSame( $tone, $badge['tone'] );
	}

	/**
	 * The Free badge must not claim a paid plan, however the translator renders it.
	 *
	 * @return void
	 */
	public function test_free_never_mentions_pro(): void {
		$badge = PlanBadge::of( Entitlement::free() );

		self::assertSame( 'free', $badge['code'] );
		self::assertStringNotContainsString( 'Pro', PlanBadge::text( $badge, new WpTranslator() ) );
	}

	/**
	 * A key that no longer holds is grey and says what happened, with the date it carries.
	 *
	 * @return void
	 */
	public function test_a_lapsed_plan_is_grey_and_dated(): void {
		$until = new DateTimeImmutable( '2026-02-01 00:00:00' );

		$expired = PlanBadge::of( Entitlement::of( Plan::Solo, LicenseStatus::Expired, 3, $until ) );
		$revoked = PlanBadge::of( Entitlement::of( Plan::Solo, LicenseStatus::Revoked ) );
		$invalid = PlanBadge::of( Entitlement::of( Plan::Free, LicenseStatus::Invalid ) );

		self::assertSame( 'Pro · Solo expired on 2026-02-01', PlanBadge::text( $expired, new WpTranslator() ) );
		self::assertSame( PlanBadge::TONE_MUTED, $expired['tone'] );
		self::assertSame( 'Licence revoked', PlanBadge::text( $revoked, new WpTranslator() ) );
		self::assertSame( 'Licence not valid', PlanBadge::text( $invalid, new WpTranslator() ) );
		self::assertSame( PlanBadge::TONE_MUTED, $revoked['tone'] );
		self::assertSame( PlanBadge::TONE_MUTED, $invalid['tone'] );
	}

	/**
	 * The markup is escaped and carries its tone class, so the stylesheet can colour it.
	 *
	 * @return void
	 */
	public function test_the_badge_renders_escaped_markup(): void {
		$html = PlanBadge::html( PlanBadge::of( Entitlement::free() ), new WpTranslator() );

		self::assertStringContainsString( 'class="las-badge las-badge--neutral"', $html );
		self::assertStringContainsString( 'Free plan', $html );
	}

	/**
	 * The trial countdown is read from the same option the add-on writes.
	 *
	 * @return void
	 */
	public function test_trial_days_left_come_from_the_trial_option(): void {
		$clock = new FrozenClock( '2026-12-30T00:00:00+00:00' );
		$start = ( new DateTimeImmutable( '2026-12-18 00:00:00' ) )->getTimestamp();

		$this->options()->set( LicenseOptions::TRIAL_STARTED, (string) $start );

		self::assertSame( 2, PlanBadge::trialDaysLeft( $clock ) );
	}

	/**
	 * No trial option means no countdown, not a negative number.
	 *
	 * @return void
	 */
	public function test_no_trial_option_means_zero_days(): void {
		self::assertSame( 0, PlanBadge::trialDaysLeft( new FrozenClock( '2026-12-30T00:00:00+00:00' ) ) );
	}
}
