<?php
/**
 * ADR-125 layer C: the opt-in expiry reminder — off unless ticked, one email per milestone, from this
 * site to its own admin address and nowhere else.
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
use AntiSpam\Pro\ExpiryMailer;
use AntiSpam\Pro\LicenseSection;
use AntiSpam\Tests\Support\EntitledLicenseProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;

/**
 * The reminder is the only place in the plugin that calls `wp_mail()`, so every assertion here is about
 * *whether* a letter leaves the site, not about its formatting.
 */
final class ExpiryMailerTest extends WordPressTestCase {

	/**
	 * Frozen "now" every test counts from.
	 */
	private const NOW = '2026-06-01T00:00:00+00:00';

	/**
	 * Letters `wp_mail()` would have sent, in order.
	 *
	 * @var list<array{to:string,subject:string,body:string}>
	 */
	private array $sent = array();

	/**
	 * Stubs mail and cron so a test can see what was sent and scheduled.
	 *
	 * @return void
	 */
	private function stubMailAndCron(): void {
		$sent = &$this->sent;

		Functions\when( 'wp_mail' )->alias(
			static function ( string $to, string $subject = '', string $body = '' ) use ( &$sent ): bool {
				$sent[] = array(
					'to'      => $to,
					'subject' => $subject,
					'body'    => $body,
				);

				return true;
			}
		);
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( true );

		$this->options()->set( 'admin_email', 'owner@example.test' );
	}

	/**
	 * Mailer wired to a key that expires a given number of days from the frozen now.
	 *
	 * @param int         $daysLeft   Days until expiry (negative means already expired).
	 * @param FrozenClock $clock      Clock under test.
	 * @return ExpiryMailer
	 */
	private function mailer( int $daysLeft, FrozenClock $clock ): ExpiryMailer {
		$now     = new DateTimeImmutable( self::NOW );
		$expires = $now->modify( ( $daysLeft >= 0 ? '+' : '' ) . $daysLeft . ' days' );

		return new ExpiryMailer(
			new WpTranslator(),
			$clock,
			new EntitledLicenseProvider(
				Entitlement::of(
					Plan::Studio,
					$daysLeft >= 0 ? LicenseStatus::Active : LicenseStatus::Expired,
					1,
					$expires
				)
			)
		);
	}

	/**
	 * Off by default: a fresh install sends nothing and the option is simply absent.
	 *
	 * @return void
	 */
	public function test_the_reminder_is_off_unless_ticked(): void {
		$this->stubMailAndCron();

		$mailer = $this->mailer( 10, new FrozenClock( self::NOW ) );

		self::assertFalse( $mailer->enabled() );

		$mailer->run();

		self::assertSame( array(), $this->sent );
	}

	/**
	 * Tick it: one letter goes out, to the site's own admin address, and a second run repeats nothing.
	 *
	 * @return void
	 */
	public function test_one_milestone_is_announced_once(): void {
		$this->stubMailAndCron();

		$clock  = new FrozenClock( self::NOW );
		$mailer = $this->mailer( 10, $clock );

		$mailer->setEnabled( true );
		$mailer->run();

		self::assertCount( 1, $this->sent );
		self::assertSame( 'owner@example.test', $this->sent[0]['to'] );
		self::assertStringContainsString( '10', $this->sent[0]['subject'] );
		self::assertStringContainsString( '2026-06-11', $this->sent[0]['body'] );

		$mailer->run();
		$clock->advance( \DAY_IN_SECONDS );
		$mailer->run();

		self::assertCount( 1, $this->sent, 'the same milestone must not be sent twice' );
	}

	/**
	 * The second threshold is its own announcement: 14 days, then 2 days.
	 *
	 * @return void
	 */
	public function test_the_second_threshold_announces_itself(): void {
		$this->stubMailAndCron();

		$clock  = new FrozenClock( self::NOW );
		$mailer = $this->mailer( 10, $clock );

		$mailer->setEnabled( true );
		$mailer->run();

		// Two days before expiry: another threshold, so another letter.
		$clock->advance( 8 * \DAY_IN_SECONDS );
		$mailer->run();

		self::assertCount( 2, $this->sent );
	}

	/**
	 * A key that is not about to expire is nobody's business — no letter and no stamp.
	 *
	 * @return void
	 */
	public function test_a_key_far_from_expiry_sends_nothing(): void {
		$this->stubMailAndCron();

		$clock  = new FrozenClock( self::NOW );
		$mailer = $this->mailer( 60, $clock );

		$mailer->setEnabled( true );
		$mailer->run();

		self::assertSame( array(), $this->sent );
	}

	/**
	 * An expired or date-less entitlement produces no email: the screen already says so.
	 *
	 * @return void
	 */
	public function test_an_expired_key_sends_nothing(): void {
		$this->stubMailAndCron();

		$clock  = new FrozenClock( self::NOW );
		$mailer = $this->mailer( -1, $clock );

		$mailer->setEnabled( true );
		$mailer->run();

		self::assertSame( array(), $this->sent );
	}

	/**
	 * Turning the box off stops the job and forgets the stamp, so ticking it again starts over.
	 *
	 * @return void
	 */
	public function test_unticking_forgets_the_stamp_and_the_schedule(): void {
		$this->stubMailAndCron();

		$clock  = new FrozenClock( self::NOW );
		$mailer = $this->mailer( 10, $clock );

		$mailer->setEnabled( true );
		$mailer->run();
		self::assertCount( 1, $this->sent );

		$cleared = 0;

		Functions\when( 'wp_clear_scheduled_hook' )->alias(
			static function () use ( &$cleared ): bool {
				++$cleared;

				return true;
			}
		);

		$mailer->setEnabled( false );

		self::assertFalse( $mailer->enabled() );
		self::assertSame( '', $this->options()->get( LicenseOptions::EXPIRY_NOTICE, '' ) );
		self::assertSame( 1, $cleared );

		// Ticking it again announces the same milestone once more, because nothing is remembered.
		$mailer->setEnabled( true );
		$mailer->run();

		self::assertCount( 2, $this->sent );
	}

	/**
	 * Saving the settings form for any other reason must not touch the option or cron.
	 *
	 * @return void
	 */
	public function test_an_untouched_box_is_a_no_op(): void {
		Functions\expect( 'wp_clear_scheduled_hook' )->never();
		Functions\expect( 'wp_schedule_event' )->never();
		Functions\expect( 'wp_mail' )->never();

		$section = new LicenseSection( new WpTranslator() );

		$section->onSaved( array( 'fail_mode' => 'open' ) );

		self::assertFalse( ( new ExpiryMailer( new WpTranslator() ) )->enabled() );
	}

	/**
	 * The checkbox in the settings form is what turns the reminder on.
	 *
	 * @return void
	 */
	public function test_ticking_the_box_turns_the_reminder_on(): void {
		$this->stubMailAndCron();

		$section = new LicenseSection( new WpTranslator() );

		$section->onSaved(
			array(
				LicenseSection::EXPIRY_FIELD => '1',
				'fail_mode'                  => 'open',
			)
		);

		self::assertTrue( ( new ExpiryMailer( new WpTranslator() ) )->enabled() );

		// Saving the form again without the box turns it back off.
		$section->onSaved( array( 'fail_mode' => 'open' ) );

		self::assertFalse( ( new ExpiryMailer( new WpTranslator() ) )->enabled() );
	}

	/**
	 * PN-8: a ticked box with no sending address is silence, and the screen gets told why.
	 *
	 * @return void
	 */
	public function test_a_ticked_box_without_an_address_reports_itself(): void {
		$this->stubMailAndCron();

		$clock  = new FrozenClock( self::NOW );
		$mailer = $this->mailer( 10, $clock );

		self::assertNull( $mailer->warn(), 'off means nothing to promise, so nothing to warn about' );

		$mailer->setEnabled( true );
		$this->options()->set( 'admin_email', '' );

		self::assertSame( 'settings.license.email_dead', $mailer->warn() );

		$mailer->run();

		self::assertSame( array(), $this->sent );
	}

	/**
	 * PN-8: a mailer that refused leaves a mark; the next letter that does go out clears it.
	 *
	 * @return void
	 */
	public function test_a_refused_letter_is_reported_and_a_sent_one_clears_it(): void {
		$this->stubMailAndCron();

		$clock  = new FrozenClock( self::NOW );
		$mailer = $this->mailer( 10, $clock );

		$mailer->setEnabled( true );

		Functions\when( 'wp_mail' )->justReturn( false );
		$mailer->run();

		self::assertSame( 'settings.license.email_dead', $mailer->warn() );
		self::assertSame( '', $this->options()->get( LicenseOptions::EXPIRY_NOTICE, '' ), 'a refused letter must not be stamped as sent' );

		$this->stubMailAndCron();
		$mailer->run();

		self::assertCount( 1, $this->sent );
		self::assertNull( $mailer->warn(), 'a letter that went out clears the warning' );
	}
}
