<?php
/**
 * The `admin_notices` line of docs/PAID-NOTICES.md: for licence states that are an event rather than a
 * date — revoked, unverifiable, trial over, plan lost. One event, one banner, on our own screens only.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\PlanMilestone;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTelemetry;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Platform\WordPress\Support\TranslationKeys;
use AntiSpam\Platform\WordPress\Support\VendorKey;
use AntiSpam\Pro\LicenseStateNotice;
use AntiSpam\Pro\TrialPolicy;
use AntiSpam\Tests\Support\EntitledLicenseProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;

/**
 * The banner is markup, not a message: nothing here touches a mailer, and every assertion is about
 * *whether* something is printed on this page load.
 */
final class LicenseStateNoticeTest extends WordPressTestCase {

	/**
	 * Frozen "now" every test counts from.
	 */
	private const NOW = '2026-06-01T00:00:00+00:00';

	/**
	 * Stubs the screen and the URL helper the notice calls.
	 *
	 * @param string $screenId Current admin screen id.
	 * @return void
	 */
	private function stubScreen( string $screenId = 'dashboard' ): void {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $screenId ) );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
	}

	/**
	 * Notice wired to one entitlement and the frozen clock.
	 *
	 * @param Entitlement $entitlement Entitlement under test.
	 * @param FrozenClock $clock       Clock under test.
	 * @return LicenseStateNotice
	 */
	private function notice( Entitlement $entitlement, FrozenClock $clock ): LicenseStateNotice {
		return new LicenseStateNotice(
			new WpTranslator(),
			$clock,
			new EntitledLicenseProvider( $entitlement ),
			new TrialPolicy( $clock )
		);
	}

	/**
	 * Captures what the notice prints on this page load.
	 *
	 * @param LicenseStateNotice $notice Notice under test.
	 * @return string
	 */
	private function html( LicenseStateNotice $notice ): string {
		\ob_start();
		$notice->render();
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}

	/**
	 * PN-1: a revoked key is announced once, as a fact rather than a warning.
	 *
	 * @return void
	 */
	public function test_a_revoked_key_is_announced_once(): void {
		$this->stubScreen();

		$clock  = new FrozenClock( self::NOW );
		$notice = $this->notice( Entitlement::of( Plan::Studio, LicenseStatus::Revoked, 1 ), $clock );
		$html   = $this->html( $notice );

		self::assertStringContainsString( 'notice-info', $html );
		self::assertStringContainsString( 'refunded or revoked', $html );
		self::assertStringNotContainsString( 'notice-warning', $html );
		self::assertNotSame( '', (string) $this->options()->get( LicenseOptions::STATE_NOTICE, '' ), 'the event was not stamped' );

		$loaded = $this->options()->get( LicenseOptions::STATE_NOTICE, '' );

		self::assertSame( '', $this->html( $notice ), 'the same event must not be announced twice' );
		self::assertSame( $loaded, $this->options()->get( LicenseOptions::STATE_NOTICE, '' ), 'a second render rewrote the stamp' );
	}

	/**
	 * PN-2: a stored key this build cannot verify says so — it is not "paste the whole key again".
	 *
	 * @return void
	 */
	public function test_an_unverifiable_key_gets_the_broken_sentence(): void {
		$this->stubScreen();

		// The checkout ships the pinned public key, which is the untampered half of this branch.
		self::assertFalse( VendorKey::tampered(), 'the test checkout is expected to carry the pinned key' );

		$notice  = $this->notice( Entitlement::of( Plan::Free, LicenseStatus::Invalid ), new FrozenClock( self::NOW ) );
		$message = $notice->message();

		self::assertNotNull( $message );
		self::assertSame( 'settings.license.broken', $message['key'] );
		self::assertStringContainsString( 'notice-warning', $message['class'] );
		self::assertSame( 'settings.license.broken', $this->keyOf( $notice ) );
	}

	/**
	 * PN-3: the end of the trial is a fact; a working plan has nothing to announce; other screens and
	 * users without `manage_options` hear nothing.
	 *
	 * @return void
	 */
	public function test_the_trial_end_is_announced_and_nothing_else_is(): void {
		$this->stubScreen();

		$clock = new FrozenClock( self::NOW );
		$over  = $this->notice( Entitlement::free(), $clock );

		$this->options()->set( TrialPolicy::OPTION, (string) ( ( new DateTimeImmutable( self::NOW ) )->getTimestamp() - ( 15 * \DAY_IN_SECONDS ) ) );

		$message = $over->message();

		self::assertNotNull( $message );
		self::assertSame( 'license.state.trial_over', $message['key'] );
		self::assertSame( 'notice notice-info', $message['class'] );

		$active = $this->notice( Entitlement::of( Plan::Studio, LicenseStatus::Active ), $clock );

		self::assertNull( $active->message(), 'a working plan has no state to announce' );
	}

	/**
	 * PN-3 (continued): a foreign screen, or a user who cannot act, gets no banner at all.
	 *
	 * @return void
	 */
	public function test_foreign_screens_and_other_users_see_nothing(): void {
		$clock  = new FrozenClock( self::NOW );
		$notice = $this->notice( Entitlement::of( Plan::Studio, LicenseStatus::Revoked, 1 ), $clock );

		$this->stubScreen( 'edit-post' );
		self::assertSame( '', $this->html( $notice ) );
		self::assertSame( '', (string) $this->options()->get( LicenseOptions::STATE_NOTICE, '' ) );

		$this->stubScreen();
		Functions\when( 'current_user_can' )->justReturn( false );
		self::assertSame( '', $this->html( $notice ) );
		self::assertSame( '', (string) $this->options()->get( LicenseOptions::STATE_NOTICE, '' ) );
	}

	/**
	 * PN-4: a plan that fell back to Free is announced once, with one option write.
	 *
	 * @return void
	 */
	public function test_a_lost_plan_is_announced_once(): void {
		$this->stubScreen();

		$clock     = new FrozenClock( self::NOW );
		$milestone = new PlanMilestone( new WpTelemetry( new WpSettingsRepository() ) );

		// The event itself: the site had a paid plan, and now it does not.
		$milestone->observe( Entitlement::of( Plan::Studio, LicenseStatus::Active ) );
		$milestone->observe( Entitlement::free() );

		self::assertNotNull( PlanMilestone::lostAt(), 'the plan loss was not recorded' );

		// Pin the moment to the frozen clock, which is what the notice compares against.
		$this->options()->set( PlanMilestone::LOST_OPTION, (string) ( new DateTimeImmutable( self::NOW ) )->getTimestamp() );

		$writes = array();
		$store  = $this->options();

		Functions\when( 'update_option' )->alias(
			static function ( string $name, mixed $value ) use ( &$writes, $store ): bool {
				$writes[] = $name;

				return $store->set( $name, $value );
			}
		);

		$notice  = $this->notice( Entitlement::free(), $clock );
		$message = $notice->message();

		self::assertNotNull( $message );
		self::assertSame( 'license.state.plan_lost', $message['key'] );
		self::assertNotSame( '', $this->html( $notice ) );
		self::assertSame( array( LicenseOptions::STATE_NOTICE ), $writes, 'one event, one option write' );
		self::assertNotSame( '', (string) $this->options()->get( LicenseOptions::STATE_NOTICE, '' ) );

		self::assertSame( '', $this->html( $notice ), 'the plan loss must not be announced twice' );
	}

	/**
	 * PN-5: an expired key belongs to `ExpiryNotice` — the two banners never say the same thing twice.
	 *
	 * @return void
	 */
	public function test_an_expired_key_is_left_to_the_expiry_notice(): void {
		$expires = ( new DateTimeImmutable( self::NOW ) )->modify( '-3 days' );
		$notice  = $this->notice( Entitlement::of( Plan::Studio, LicenseStatus::Expired, 1, $expires ), new FrozenClock( self::NOW ) );

		self::assertNull( $notice->message() );

		$expiring = $this->notice(
			Entitlement::of( Plan::Studio, LicenseStatus::Active, 1, ( new DateTimeImmutable( self::NOW ) )->modify( '+5 days' ) ),
			new FrozenClock( self::NOW )
		);

		self::assertNull( $expiring->message(), 'a date warning is ExpiryNotice\'s job' );
	}

	/**
	 * PN-6: no price, no currency, no "unlock" — the banner states what happened, it does not sell.
	 *
	 * @return void
	 */
	public function test_the_new_texts_do_not_sell(): void {
		$keys = array(
			'settings.license.broken',
			'license.state.revoked',
			'license.state.trial_over',
			'license.state.plan_lost',
		);

		foreach ( $keys as $key ) {
			$text = TranslationKeys::default( $key );

			self::assertNotSame( $key, $text, $key . ' has no English fallback' );
			self::assertSame(
				0,
				\preg_match( '/[$€£₴]|unlock|buy now|upgrade|\bprice\b|\bper (month|year|site)\b/i', $text ),
				$key . ' reads like an advertisement: ' . $text
			);
		}
	}

	/**
	 * PN-14: not one of these banners prints a licence key or a fragment of one.
	 *
	 * @return void
	 */
	public function test_the_notice_never_quotes_the_licence_key(): void {
		$this->stubScreen();

		$key = 'lic_eyJwbGFuIjoic3R1ZGlvIn0.c2lnbmF0dXJl';
		$this->options()->set( LicenseOptions::KEY, $key );

		$html = $this->html( $this->notice( Entitlement::of( Plan::Studio, LicenseStatus::Revoked, 1 ), new FrozenClock( self::NOW ) ) );

		self::assertNotSame( '', $html );
		self::assertStringNotContainsString( 'lic_', $html );
		self::assertStringNotContainsString( \substr( $key, 4, 8 ), $html );
	}

	/**
	 * PN-15: the same state for a *second* key is a new event, not a banner already spent.
	 *
	 * @return void
	 */
	public function test_a_new_key_is_a_new_event(): void {
		$this->stubScreen();

		$notice = $this->notice( Entitlement::of( Plan::Free, LicenseStatus::Invalid ), new FrozenClock( self::NOW ) );

		$this->options()->set( LicenseOptions::KEY, 'LA1.' . \str_repeat( 'a', 24 ) . '.' . \str_repeat( 'b', 64 ) );
		self::assertNotSame( '', $this->html( $notice ), 'the first unverifiable key was not announced' );
		self::assertSame( '', $this->html( $notice ), 'the same state must not be announced twice' );

		$this->options()->set( LicenseOptions::KEY, 'LA1.' . \str_repeat( 'c', 24 ) . '.' . \str_repeat( 'd', 64 ) );
		self::assertNotSame( '', $this->html( $notice ), 'a different key of the same state is a new event' );
	}

	/**
	 * Translation key the notice would print for this entitlement, as the screen would read it.
	 *
	 * @param LicenseStateNotice $notice Notice under test.
	 * @return string
	 */
	private function keyOf( LicenseStateNotice $notice ): string {
		$message = $notice->message();

		return null === $message ? '' : $message['key'];
	}
}
