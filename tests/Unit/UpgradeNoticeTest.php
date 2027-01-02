<?php
/**
 * ADR-238 — the paid add-on reminder: free build only, one line per release line, own screen only,
 * and zero behaviour change for the free plugin (FR-5.1 … FR-5.7).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Platform\WordPress\Admin\UpgradeDismissHandler;
use AntiSpam\Platform\WordPress\Admin\UpgradeNotice;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Support\TranslationKeys;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Tests\Support\FixedDecisionLogReader;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * The notice is markup and one option; nothing here touches the network or the database.
 */
final class UpgradeNoticeTest extends WordPressTestCase {

	/**
	 * Frozen "now" every age is counted from.
	 */
	private const NOW = '2026-06-01T00:00:00+00:00';

	/**
	 * A free (catalog) build: the paid rows are gone, exactly as the `.org` archive ships them.
	 *
	 * @param callable $body Test body.
	 * @return void
	 */
	private function asFreeBuild( callable $body ): void {
		EntitlementRegistry::reset();

		try {
			$body();
		} finally {
			EntitlementRegistry::declareRows( PlanTable::rows() );
		}
	}

	/**
	 * Stubs the screen, the admin URL and the nonce field the notice uses.
	 *
	 * @param string $screenId Current admin screen id.
	 * @return void
	 */
	private function stubScreen( string $screenId = 'settings_page_antispam' ): void {
		Functions\when( 'get_current_screen' )->justReturn( (object) array( 'id' => $screenId ) );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( string $action, string $name ): void {
				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a test double for wp_nonce_field(), which prints its own field.
				echo '<input type="hidden" name="' . $name . '" value="nonce-' . $action . '" />';
			}
		);
	}

	/**
	 * Notice over a fixed decision log.
	 *
	 * @param int         $events Decisions in thirty days.
	 * @param FrozenClock $clock Clock under test.
	 * @return UpgradeNotice
	 */
	private function notice( int $events, FrozenClock $clock ): UpgradeNotice {
		return new UpgradeNotice(
			new FixedDecisionLogReader(
				array(),
				array(),
				array(
					'actions' => array( 'block' => $events ),
					'reasons' => array(),
					'daily'   => array(),
				)
			),
			new WpTranslator(),
			$clock
		);
	}

	/**
	 * Captures what the notice prints on this page load.
	 *
	 * @param UpgradeNotice $notice Notice under test.
	 * @return string
	 */
	private function html( UpgradeNotice $notice ): string {
		\ob_start();
		$notice->render();
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}

	/**
	 * FR-5.1: shown once a site has refused enough submissions, and gone once dismissed for this line.
	 *
	 * @return void
	 */
	public function test_it_shows_and_stops_after_a_dismissal(): void {
		$clock  = new FrozenClock( self::NOW );
		$notice = $this->notice( UpgradeNotice::MIN_EVENTS, $clock );

		self::assertTrue( $notice->shouldShow( UpgradeNotice::MIN_EVENTS, null ) );

		$this->options()->set( UpgradeNotice::OPTION, array( 'dismissed' => UpgradeNotice::generation() ) );

		self::assertFalse( $notice->shouldShow( UpgradeNotice::MIN_EVENTS, null ) );

		// A later release line may say it again.
		$this->options()->set( UpgradeNotice::OPTION, array( 'dismissed' => '0.9' ) );

		self::assertTrue( $notice->shouldShow( UpgradeNotice::MIN_EVENTS, null ) );
	}

	/**
	 * FR-5.2: events or age — either reason is enough, and nine events on an old site are not.
	 *
	 * @return void
	 */
	public function test_the_trigger_is_events_or_age(): void {
		$clock  = new FrozenClock( self::NOW );
		$notice = $this->notice( 0, $clock );
		$now    = $clock->now()->getTimestamp();

		self::assertFalse( $notice->shouldShow( 9, $now - ( UpgradeNotice::MIN_DAYS * \DAY_IN_SECONDS ) ) );
		self::assertTrue( $notice->shouldShow( UpgradeNotice::MIN_EVENTS, $now - \DAY_IN_SECONDS ) );
		self::assertTrue( $notice->shouldShow( 9, $now - ( ( UpgradeNotice::MIN_DAYS + 1 ) * \DAY_IN_SECONDS ) ) );
		self::assertFalse( $notice->shouldShow( 9, null ), 'an unknown install date proves nothing' );
	}

	/**
	 * FR-5.3: a build that already sells the add-on prints nothing at all.
	 *
	 * @return void
	 */
	public function test_a_paid_build_never_renders_it(): void {
		$this->stubScreen();
		$this->options()->set( Installer::INSTALLED_OPTION, ( new FrozenClock( self::NOW ) )->now()->getTimestamp() - ( 30 * \DAY_IN_SECONDS ) );

		self::assertSame( '', $this->html( $this->notice( UpgradeNotice::MIN_EVENTS, new FrozenClock( self::NOW ) ) ) );
		self::assertFalse( $this->options()->has( UpgradeNotice::OPTION ), 'nothing is written when nothing is shown' );
	}

	/**
	 * The same notice in the catalog build renders one accessible block with the count and the link.
	 *
	 * @return void
	 */
	public function test_the_free_build_renders_one_block(): void {
		$this->stubScreen();

		$this->asFreeBuild(
			function (): void {
				$html = $this->html( $this->notice( UpgradeNotice::MIN_EVENTS, new FrozenClock( self::NOW ) ) );

				self::assertStringContainsString( 'notice-info inline', $html );
				self::assertStringContainsString( 'role="status"', $html );
				self::assertStringContainsString( '<h2>', $html );
				self::assertStringContainsString( 'https://lean-antispam.com/', $html );
				self::assertStringContainsString( 'rel="noopener noreferrer"', $html );
				self::assertStringContainsString( (string) UpgradeNotice::MIN_EVENTS, $html );
				self::assertStringContainsString( 'action" value="' . UpgradeDismissHandler::ACTION . '"', $html );
				self::assertStringContainsString( UpgradeDismissHandler::NONCE_FIELD, $html );
			}
		);
	}

	/**
	 * FR-5.4: a user who cannot act on it never sees it, and other screens stay clean.
	 *
	 * @return void
	 */
	public function test_no_capability_or_a_foreign_screen_means_silence(): void {
		$this->asFreeBuild(
			function (): void {
				$notice = $this->notice( UpgradeNotice::MIN_EVENTS, new FrozenClock( self::NOW ) );

				$this->stubScreen( 'edit-post' );
				self::assertSame( '', $this->html( $notice ) );

				$this->stubScreen();
				Functions\when( 'current_user_can' )->justReturn( false );
				self::assertSame( '', $this->html( $notice ) );
			}
		);
	}

	/**
	 * FR-5.6: the option is stamped once, not on every render and not on every request.
	 *
	 * @return void
	 */
	public function test_the_state_is_written_once(): void {
		$this->stubScreen();

		$this->asFreeBuild(
			function (): void {
				$writes = 0;

				Functions\when( 'update_option' )->alias(
					function ( string $name, $value ) use ( &$writes ) {
						++$writes;
						$this->options()->set( $name, $value );

						return true;
					}
				);

				$notice = $this->notice( UpgradeNotice::MIN_EVENTS, new FrozenClock( self::NOW ) );

				self::assertNotSame( '', $this->html( $notice ) );
				self::assertSame( 1, $writes, 'the first render stamps the option' );
				self::assertNotSame( '', $this->html( $notice ) );
				self::assertSame( 1, $writes, 'a second render in the same request writes nothing' );

				$state = $this->options()->get( UpgradeNotice::OPTION, array() );
				self::assertIsArray( $state );
				self::assertArrayHasKey( 'shown_at', $state );
			}
		);
	}

	/**
	 * FR-5.5: the dismiss route checks the capability and the nonce, then records the release line.
	 *
	 * @return void
	 */
	public function test_dismiss_needs_capability_and_nonce(): void {
		Functions\expect( 'check_admin_referer' )->never();
		Functions\expect( 'wp_die' )->once()->andThrow( new RuntimeException( 'forbidden' ) );
		Functions\when( 'current_user_can' )->justReturn( false );

		$this->expectException( RuntimeException::class );

		( new UpgradeDismissHandler( new WpTranslator() ) )->handle();
	}

	/**
	 * A missing nonce stops the write; a valid one records `dismissed` and redirects to the settings page.
	 *
	 * @return void
	 */
	public function test_dismiss_records_the_release_line(): void {
		$redirect = '';
		$referer  = '';

		Functions\when( 'check_admin_referer' )->alias(
			static function ( string $action, string $field ) use ( &$referer ): int {
				$referer = $action . '/' . $field;

				return 1;
			}
		);
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);

		( new UpgradeDismissHandler( new WpTranslator() ) )->handle();

		self::assertSame( UpgradeDismissHandler::NONCE . '/' . UpgradeDismissHandler::NONCE_FIELD, $referer );
		self::assertSame( 'https://example.test/wp-admin/admin.php?page=' . SettingsPage::PAGE, $redirect );

		$state = $this->options()->get( UpgradeNotice::OPTION, array() );
		self::assertIsArray( $state );
		self::assertSame( UpgradeNotice::generation(), $state['dismissed'] );
		self::assertArrayHasKey( 'shown_at', $state );
	}

	/**
	 * FR-5.7: the reminder sells nothing it cannot do — no price, no currency, no "trial", no key.
	 *
	 * @return void
	 */
	public function test_the_words_are_free_of_sales_pressure(): void {
		$text = '';

		foreach ( array( 'upgrade.title', 'upgrade.what', 'upgrade.link', 'upgrade.dismiss' ) as $key ) {
			$text .= ' ' . TranslationKeys::default( $key );
		}

		self::assertDoesNotMatchRegularExpression( '/licen[cs]e|trial|unlock|€|\$|price/i', $text );
		self::assertStringContainsString( 'paid add-on', $text );
	}
}
