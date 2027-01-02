<?php
/**
 * ADR-125 layer B: the in-admin warning about an expiring or lapsed licence — shown once per milestone,
 * only to whoever can act on it, and only on the plugin's own screens.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Pro\ExpiryNotice;
use AntiSpam\Pro\LicenseSection;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Pro\TrialPolicy;
use AntiSpam\Tests\Support\EntitledLicenseProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use DateTimeImmutable;

/**
 * The notice is markup, not a message: nothing here touches a mailer, and the assertions are about
 * *whether* the banner is printed on this page load.
 */
final class ExpiryNoticeTest extends WordPressTestCase {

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
		// The licence card renders its own submit button next to the key field (docs/WP-UI-PLAN.md U1).
		Functions\when( 'submit_button' )->justReturn( '' );
	}

	/**
	 * Notice wired to a key that expires a given number of days from the frozen now.
	 *
	 * @param int         $daysLeft Days until expiry (negative means already expired).
	 * @param FrozenClock $clock    Clock under test.
	 * @return ExpiryNotice
	 */
	private function notice( int $daysLeft, FrozenClock $clock ): ExpiryNotice {
		$expires = ( new DateTimeImmutable( self::NOW ) )->modify( ( $daysLeft >= 0 ? '+' : '' ) . $daysLeft . ' days' );

		return new ExpiryNotice(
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
	 * Captures what the notice prints on this page load.
	 *
	 * @param ExpiryNotice $notice Notice under test.
	 * @return string
	 */
	private function html( ExpiryNotice $notice ): string {
		\ob_start();
		$notice->render();
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}

	/**
	 * Eleven days before expiry the dashboard carries a warning with the date and the countdown.
	 *
	 * @return void
	 */
	public function test_a_soon_expiring_key_prints_a_warning(): void {
		$this->stubScreen();

		$clock  = new FrozenClock( self::NOW );
		$notice = $this->notice( 11, $clock );
		$html   = $this->html( $notice );

		self::assertStringContainsString( 'notice-warning', $html );
		self::assertStringContainsString( '2026-06-12', $html );
		self::assertStringContainsString( '11', $html );
		self::assertStringContainsString( 'admin.php?page=antispam', $html );

		// The same page load again announces nothing: the milestone is stamped.
		self::assertSame( '', $this->html( $notice ) );
	}

	/**
	 * Far from expiry there is nothing to say.
	 *
	 * @return void
	 */
	public function test_a_key_far_from_expiry_prints_nothing(): void {
		$this->stubScreen();

		self::assertSame( '', $this->html( $this->notice( 60, new FrozenClock( self::NOW ) ) ) );
	}

	/**
	 * A lapsed key gets the informational banner, and it comes back only after the repeat window.
	 *
	 * @return void
	 */
	public function test_a_lapsed_key_warns_once_per_window(): void {
		$this->stubScreen();

		$clock  = new FrozenClock( self::NOW );
		$notice = $this->notice( -1, $clock );
		$html   = $this->html( $notice );

		self::assertStringContainsString( 'notice-info', $html );
		self::assertStringContainsString( '2026-05-31', $html );

		self::assertSame( '', $this->html( $notice ), 'the same window must not repeat the notice' );

		$clock->advance( ( ExpiryNotice::REPEAT_DAYS + 1 ) * \DAY_IN_SECONDS );

		self::assertStringContainsString( 'notice-info', $this->html( $notice ) );
	}

	/**
	 * Screens that are not ours stay clean — the notice is context, not a global banner.
	 *
	 * @return void
	 */
	public function test_other_screens_are_left_alone(): void {
		$this->stubScreen( 'edit-post' );

		self::assertSame( '', $this->html( $this->notice( 5, new FrozenClock( self::NOW ) ) ) );
		self::assertSame( '', (string) $this->options()->get( LicenseOptions::EXPIRY_NOTICE_UI, '' ) );
	}

	/**
	 * A user who cannot do anything about the licence is not told about it.
	 *
	 * @return void
	 */
	public function test_a_user_without_capability_sees_nothing(): void {
		$this->stubScreen();
		Functions\when( 'current_user_can' )->justReturn( false );

		self::assertSame( '', $this->html( $this->notice( 5, new FrozenClock( self::NOW ) ) ) );
	}

	/**
	 * Layer A: the licence screen prints the date and the countdown, not just "Active".
	 *
	 * @return void
	 */
	public function test_the_licence_screen_shows_the_date_and_the_days_left(): void {
		$this->stubScreen();
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );

		$clock   = new FrozenClock( self::NOW );
		$expires = ( new DateTimeImmutable( self::NOW ) )->modify( '+9 days' );

		EntitlementRegistry::declareProvider(
			new EntitledLicenseProvider( Entitlement::of( Plan::Studio, LicenseStatus::Active, 10, $expires ) )
		);

		try {
			$section = new LicenseSection(
				new WpTranslator(),
				new TrialPolicy( $clock ),
				new WpSettingsRepository(),
				$clock
			);

			\ob_start();
			$section->render();
			$buffered = \ob_get_clean();
			$html     = \is_string( $buffered ) ? $buffered : '';

			self::assertStringContainsString( '2026-06-10', $html );
			self::assertStringContainsString( '9', $html );
			self::assertStringContainsString( 'Active: Studio plan until', $html );
			self::assertStringContainsString( 'Sites: 1 of 10.', $html, 'used of the licence budget, not the remainder' );
			self::assertStringNotContainsString( 'Sites left to activate', $html );
		} finally {
			// The registry is process-wide: a provider left behind would outlive this test.
			EntitlementRegistry::reset();
			EntitlementRegistry::declareRows( PlanTable::rows() );
		}
	}

	/**
	 * A key with no site budget (or no date) prints no count: there is nothing to count.
	 *
	 * @return void
	 */
	public function test_a_key_without_a_budget_prints_no_sites_count(): void {
		$this->stubScreen();
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );

		$clock = new FrozenClock( self::NOW );

		EntitlementRegistry::declareProvider(
			new EntitledLicenseProvider( Entitlement::of( Plan::Solo, LicenseStatus::Active, null, ( new DateTimeImmutable( self::NOW ) )->modify( '+9 days' ) ) )
		);

		try {
			$section = new LicenseSection( new WpTranslator(), new TrialPolicy( $clock ), new WpSettingsRepository(), $clock );

			\ob_start();
			$section->render();
			$buffered = \ob_get_clean();
			$html     = \is_string( $buffered ) ? $buffered : '';

			self::assertStringContainsString( 'Active: Solo plan until', $html );
			self::assertStringNotContainsString( 'Sites:', $html, 'no budget, no count' );
		} finally {
			EntitlementRegistry::reset();
			EntitlementRegistry::declareRows( PlanTable::rows() );
		}
	}
}
