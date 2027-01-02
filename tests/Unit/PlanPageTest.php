<?php
/**
 * Docs/WP-UI-PLAN.md U5 — the Plan screen: the one place about money, and its own save route.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Support\Brand;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Platform\WordPress\Support\TranslationKeys;
use AntiSpam\Pro\LicenseSection;
use AntiSpam\Pro\PlanHandler;
use AntiSpam\Pro\PlanPage;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Pro\TrialPolicy;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The licence card keeps its place and its tests; what this asserts is the screen around it — the
 * plan matrix, the buy link, and a save route that touches the licence option and nothing else.
 */
final class PlanPageTest extends WordPressTestCase {

	/**
	 * The screen prints the licence card, the matrix and the link — and no settings form.
	 *
	 * @return void
	 */
	public function test_the_screen_prints_the_licence_card_and_the_plan_matrix(): void {
		$html = $this->render();

		self::assertStringContainsString( 'Your plan', $html );
		self::assertStringContainsString( 'name="' . LicenseOptions::KEY . '"', $html );
		self::assertStringContainsString( PlanPage::SAVE_ACTION, $html );
		self::assertStringContainsString( PlanPage::NONCE_FIELD, $html );
		self::assertStringContainsString( 'What each plan includes', $html );
		self::assertStringContainsString( 'Custom allow and deny lists', $html );
		self::assertStringContainsString( Brand::PRICING_URL, $html, 'the buy link is the brand address, not a literal' );
		self::assertSame(
			'https://lean-antispam.com/',
			Brand::PRICING_URL,
			'the price grid lives on the home page (ADR-221), and /pricing answers 404'
		);
		self::assertStringNotContainsString( '/pricing', $html, 'the buy or renew button opens the site home page' );
		self::assertStringNotContainsString( 'options.php', $html, 'the plan form never posts to the free plugin\'s option group' );
		self::assertStringNotContainsString( 'antispam_settings[', $html, 'no core setting lives on this screen' );
	}

	/**
	 * Every row of `PlanTable` is a column of the matrix: the table and the gates cannot drift.
	 *
	 * @return void
	 */
	public function test_the_matrix_lists_every_feature_of_the_plan_table(): void {
		$html = $this->render();

		foreach ( \array_keys( PlanTable::rows() ) as $plan ) {
			self::assertStringContainsString( 'Pro · ' . \ucfirst( $plan ), $html );
		}

		$matrix = \substr( $html, (int) \strpos( $html, 'What each plan includes' ) );

		self::assertSame(
			\count( \AntiSpam\Core\Domain\Feature::cases() ),
			\substr_count( $matrix, '<th scope="row">' ),
			'one row per feature'
		);
	}

	/**
	 * Every row of the matrix explains itself: a label like "Proof-of-work challenge" is not an answer
	 * to "what is that and what do I get" (docs/PLAN-FEATURE-EXPLAIN.md). Same gate keeps `Feature`
	 * and the explanation keys from drifting — a case without `planpage.about.<value>` would print the
	 * raw key on the screen.
	 *
	 * @return void
	 */
	public function test_every_feature_row_carries_its_explanation(): void {
		$html   = $this->render();
		$matrix = \substr( $html, (int) \strpos( $html, 'What each plan includes' ) );

		self::assertSame(
			\count( \AntiSpam\Core\Domain\Feature::cases() ),
			\substr_count( $matrix, '<p class="las-info__panel">' ),
			'one disclosure per feature row'
		);
		self::assertStringContainsString( 'las-info"><summary><span class="screen-reader-text">', $matrix, 'the control is a native <details>, not a popup' );

		foreach ( \AntiSpam\Core\Domain\Feature::cases() as $feature ) {
			self::assertArrayHasKey(
				'planpage.about.' . $feature->value,
				TranslationKeys::all(),
				'no explanation text for ' . $feature->value
			);
		}

		self::assertStringContainsString( 'pays processor time for every attempt', $html );
	}

	/**
	 * A build that sells nothing renders nothing: no rows, no screen.
	 *
	 * @return void
	 */
	public function test_the_screen_is_silent_without_paid_rows(): void {
		EntitlementRegistry::reset();

		try {
			self::assertSame( '', $this->render() );
		} finally {
			EntitlementRegistry::declareRows( PlanTable::rows() );
		}
	}

	/**
	 * The save route stores a well-formed key and redirects back to the screen with its flag.
	 *
	 * @return void
	 */
	public function test_the_save_route_stores_the_key_and_redirects(): void {
		$key      = 'LA1.' . \str_repeat( 'a', 24 ) . '.' . \str_repeat( 'b', 64 );
		$redirect = '';

		$this->stubSave( $key );

		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);

		( new PlanHandler( new WpTranslator(), null, new WpRequestReader(), new InMemorySettingsRepository() ) )->handle();

		self::assertSame( $key, $this->options()->get( LicenseOptions::KEY ) );
		self::assertStringContainsString( 'page=' . PlanPage::PAGE, $redirect );
		self::assertStringContainsString( 'antispam_plan_saved=1', $redirect );
	}

	/**
	 * The trial box starts the trial once; the field rides in this form, not in the settings form.
	 *
	 * @return void
	 */
	public function test_the_save_route_starts_the_trial(): void {
		$this->stubSave( '', '1' );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		( new PlanHandler( new WpTranslator(), null, new WpRequestReader(), new InMemorySettingsRepository() ) )->handle();

		self::assertGreaterThan( 0, (int) $this->options()->get( TrialPolicy::OPTION ) );
	}

	/**
	 * The WooCommerce hold threshold is saved from this form, clamped to 1..100 like the free form.
	 *
	 * @return void
	 */
	public function test_the_save_route_clamps_the_order_hold_threshold(): void {
		$settings = new InMemorySettingsRepository();

		$this->stubSave( '', '', '999' );
		Functions\when( 'wp_safe_redirect' )->justReturn( true );

		( new PlanHandler( new WpTranslator(), null, new WpRequestReader(), $settings ) )->handle();

		self::assertSame( 100, $settings->get( SettingKey::ThresholdOrderHold )->asInt() );
	}

	/**
	 * The screen offers "Remove key" only when a key is stored — the button that empties the field the
	 * admin cannot see into (ADR-256).
	 *
	 * @return void
	 */
	public function test_the_remove_button_shows_only_with_a_stored_key(): void {
		self::assertStringNotContainsString( 'name="' . LicenseSection::REMOVE_FIELD . '"', $this->render() );

		$this->options()->set( LicenseOptions::KEY, 'LA1.' . \str_repeat( 'a', 24 ) . '.' . \str_repeat( 'b', 64 ) );

		$html = $this->render();

		self::assertStringContainsString( 'name="' . LicenseSection::REMOVE_FIELD . '"', $html );
		self::assertStringContainsString( 'Removes the key from this site only', $html );
	}

	/**
	 * Pressing "Remove key" stores the empty key — whatever the masked field posted — and lands back on
	 * the screen with the removal flag (ADR-256).
	 *
	 * @return void
	 */
	public function test_the_remove_button_clears_the_key_and_redirects(): void {
		$this->options()->set( LicenseOptions::KEY, 'LA1.' . \str_repeat( 'a', 24 ) . '.' . \str_repeat( 'b', 64 ) );

		$redirect = '';

		$this->stubSave( '********', '', '', '', '1' );
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);

		( new PlanHandler( new WpTranslator(), null, new WpRequestReader(), new InMemorySettingsRepository() ) )->handle();

		self::assertSame( '', $this->options()->get( LicenseOptions::KEY ) );
		self::assertStringContainsString( 'antispam_plan_removed=1', $redirect );
		self::assertStringNotContainsString( 'antispam_plan_saved', $redirect );
	}

	/**
	 * The flag of the removal is printed as its own sentence, not the generic "settings were saved".
	 *
	 * @return void
	 */
	public function test_the_removal_flag_prints_its_own_notice(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the test writes the redirect flag itself.
		$_GET = array( 'antispam_plan_removed' => '1' );

		try {
			self::assertStringContainsString( 'The key was removed from this site', $this->render() );
		} finally {
			$_GET = array();
		}
	}

	/**
	 * Renders the page over the licence card's stubs.
	 *
	 * @return string
	 */
	private function render(): string {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'get_transient' )->justReturn( false );
		Functions\when( 'delete_transient' )->justReturn( true );
		Functions\when( 'checked' )->justReturn( '' );
		Functions\when( 'is_multisite' )->justReturn( false );
		Functions\when( 'submit_button' )->alias(
			static function ( $text = null, $type = 'primary', $name = 'submit', $wrap = true ): void {
				unset( $type, $wrap );

				$button = '<input type="submit" name="' . \htmlspecialchars( (string) $name, \ENT_QUOTES ) . '" value="'
					. \htmlspecialchars( (string) $text, \ENT_QUOTES ) . '" />';

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double, nothing is printed to a browser.
				echo $button;
			}
		);
		Functions\when( 'wp_nonce_field' )->alias(
			static function ( $action = -1, $name = '_wpnonce' ): void {
				unset( $action );

				$field = '<input type="hidden" name="' . \htmlspecialchars( (string) $name, \ENT_QUOTES ) . '" value="nonce" />';

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double, nothing is printed to a browser.
				echo $field;
			}
		);
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => '/wp-admin/' . $path );

		\ob_start();
		( new PlanPage( new WpTranslator() ) )->render();
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}

	/**
	 * Stubs of the save route's guards, the option store and the cron rescheduling, and the posted form.
	 *
	 * @param string $key       Licence key field.
	 * @param string $trial     Trial box.
	 * @param string $orderHold Order-hold threshold.
	 * @param string $expiry    Expiry reminder box.
	 * @param string $remove    Value of the "Remove key" button, empty when it was not pressed.
	 * @return void
	 */
	private function stubSave( string $key, string $trial = '', string $orderHold = '', string $expiry = '', string $remove = '' ): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->with( PlanHandler::NONCE, PlanHandler::NONCE_FIELD );
		Functions\when( 'wp_unslash' )->alias( static fn ( $value ) => $value );
		Functions\when( 'sanitize_text_field' )->alias( static fn ( $value ): string => \trim( (string) $value ) );
		Functions\when( 'get_option' )->alias( fn ( string $option, $fallback = false ) => $this->options()->get( $option, $fallback ) );
		Functions\when( 'update_option' )->alias( fn ( string $option, $value ): bool => $this->options()->set( $option, $value ) );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( true );
		Functions\when( 'admin_url' )->justReturn( '/wp-admin/admin.php' );
		Functions\when( 'add_query_arg' )->alias(
			static function ( array $args, string $url ): string {
				return $url . '?' . \http_build_query( $args );
			}
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test writes the posted form itself.
		$_POST = array(
			PlanPage::KEY_FIELD          => $key,
			LicenseSection::TRIAL_FIELD  => $trial,
			PlanPage::ORDER_HOLD_FIELD   => $orderHold,
			LicenseSection::EXPIRY_FIELD => $expiry,
			LicenseSection::REMOVE_FIELD => $remove,
		);
	}
}
