<?php
/**
 * Tests for the settings screen: sanitisation, capability and escaping (T8.1, T8.2, T8.5).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * Everything that reaches the database is validated here, not in the Core.
 */
final class SettingsPageTest extends WordPressTestCase {

	/**
	 * Sanitisation clamps ranges, enforces ordering and rejects unknown values.
	 *
	 * @return void
	 */
	public function test_sanitize_clamps_and_orders(): void {
		$page = $this->page();

		$clean = $page->sanitize(
			array(
				SettingsPage::FORM_MARKER             => '1',
				SettingKey::ThresholdBlock->value     => '40',
				SettingKey::ThresholdReview->value    => '90',
				SettingKey::ThresholdChallenge->value => '10',
				SettingKey::RemoteTimeoutMs->value    => '999999',
				SettingKey::ReputationTtl->value      => '1',
				SettingKey::FailMode->value           => 'not-a-mode',
				'unknown_key'                         => 'x',
			)
		);

		self::assertSame( '90', $clean[ SettingKey::ThresholdBlock->value ] );
		self::assertSame( '40', $clean[ SettingKey::ThresholdReview->value ] );
		self::assertSame( '10', $clean[ SettingKey::ThresholdChallenge->value ] );
		self::assertSame( '5000', $clean[ SettingKey::RemoteTimeoutMs->value ] );
		self::assertSame( '60', $clean[ SettingKey::ReputationTtl->value ] );
		self::assertSame( FailMode::FailOpen->value, $clean[ SettingKey::FailMode->value ] );
		self::assertArrayNotHasKey( 'unknown_key', $clean );
	}

	/**
	 * A valid fail mode survives, non-array input does not break the callback, and a write through
	 * the repository — the whole option, no form marker — is passed through untouched (ADR-262).
	 *
	 * @return void
	 */
	public function test_sanitize_accepts_valid_mode_and_ignores_garbage(): void {
		$page = $this->page();

		self::assertSame(
			FailMode::FailClosed->value,
			$page->sanitize(
				array(
					SettingsPage::FORM_MARKER   => '1',
					SettingKey::FailMode->value => 'fail_closed',
				)
			)[ SettingKey::FailMode->value ]
		);
		self::assertSame( array(), $page->sanitize( 'not-an-array' ) );
		self::assertSame(
			array( SettingKey::EarlyPolicy->value => '{"enabled":true}' ),
			$page->sanitize( array( SettingKey::EarlyPolicy->value => '{"enabled":true}' ) ),
			'a repository write was read as a form submission'
		);
	}

	/**
	 * The option is registered with our sanitiser.
	 *
	 * @return void
	 */
	public function test_option_is_registered_with_sanitizer(): void {
		Functions\expect( 'register_setting' )->once()->with(
			SettingsPage::GROUP,
			WpSettingsRepository::OPTION,
			\Mockery::on(
				static fn ( array $args ): bool => 'array' === $args['type'] && \is_callable( $args['sanitize_callback'] )
			)
		);

		$this->page()->registerSetting();

		self::assertTrue( true );
	}

	/**
	 * The page requires the `manage_options` capability.
	 *
	 * @return void
	 */
	public function test_page_is_capability_protected(): void {
		// One top-level Lean-AntiSpam menu, not four rows under Settings (the sibling pages hang off it).
		Functions\expect( 'add_menu_page' )->once()->with(
			\Mockery::type( 'string' ),
			\Mockery::type( 'string' ),
			'manage_options',
			SettingsPage::PAGE,
			\Mockery::type( 'array' ),
			\Mockery::type( 'string' ),
			\Mockery::type( 'int' )
		);
		Functions\expect( 'add_submenu_page' )->once()->with(
			SettingsPage::PAGE,
			\Mockery::type( 'string' ),
			\Mockery::type( 'string' ),
			'manage_options',
			SettingsPage::PAGE,
			\Mockery::type( 'array' )
		);

		$this->page()->addPage();

		self::assertTrue( true );
	}

	/**
	 * Rendering without the capability stops with wp_die instead of printing settings.
	 *
	 * @return void
	 */
	public function test_render_dies_without_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'wp_die' ) );

		$stopped = false;

		try {
			$this->page()->render();
		} catch ( \RuntimeException $exception ) {
			$stopped = true;
		}

		self::assertTrue( $stopped, 'Rendering must stop for users without manage_options.' );
	}

	/**
	 * Rendering escapes every value and renders a nonce-protected form.
	 *
	 * @return void
	 */
	public function test_render_outputs_escaped_form(): void {
		$this->options()->set(
			WpSettingsRepository::OPTION,
			array(
				SettingKey::FailMode->value       => '"><script>alert(1)</script>',
				SettingKey::ThresholdBlock->value => '70',
			)
		);

		Functions\expect( 'settings_fields' )->once()->with( SettingsPage::GROUP );
		Functions\expect( 'submit_button' )->times( 5 );
		Functions\when( 'selected' )->alias(
			static function ( $current, $expected, bool $display = true ): string {
				unset( $display );

				return (string) $current === (string) $expected ? ' selected' : '';
			}
		);
		// Brain Monkey defines a stubbed function for the rest of the process, so a test that renders
		// after another one has stubbed `wp_next_scheduled` sees `function_exists()` flip to true and
		// calls the stub un-mocked. Stubbing it here makes the test independent of file order.
		Functions\when( 'wp_next_scheduled' )->justReturn( false );

		\ob_start();
		$this->page()->render();
		$buffered = \ob_get_clean();
		$html     = \is_string( $buffered ) ? $buffered : '';

		self::assertStringContainsString( 'options.php', $html );
		self::assertStringNotContainsString( '<script>', $html, 'Stored values must never be printed unescaped.' );
		self::assertStringContainsString( 'antispam_settings[fail_mode]', $html );
		self::assertStringContainsString( 'value="70"', $html );
	}

	/**
	 * Docs/WP-UI-PLAN.md U4: five cards in the order an admin asks, a nav of anchors, one save button
	 * per card — and telemetry last, collapsed.
	 *
	 * @return void
	 */
	public function test_render_prints_five_cards_with_their_own_save_button(): void {
		Functions\when( 'submit_button' )->alias(
			static function ( $text = null, $type = 'primary', $name = 'submit', $wrap = true ): void {
				unset( $type, $wrap );

				$button = '<input type="submit" name="' . \htmlspecialchars( (string) $name, \ENT_QUOTES ) . '" value="'
					. \htmlspecialchars( (string) $text, \ENT_QUOTES ) . '" />';

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double, nothing is printed to a browser.
				echo $button;
			}
		);
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'settings_fields' )->justReturn( '' );

		\ob_start();
		$this->page()->render();
		$buffered = \ob_get_clean();
		$html     = \is_string( $buffered ) ? $buffered : '';

		$cards = array( 'defense', 'early', 'data', 'external', 'telemetry' );
		$last  = -1;

		foreach ( $cards as $slug ) {
			$position = \strpos( $html, 'id="las-card-' . $slug . '"' );

			self::assertIsInt( $position, 'card ' . $slug . ' is rendered' );
			self::assertGreaterThan( $last, $position, 'card ' . $slug . ' is in the order an admin asks' );
			$last = $position;

			self::assertStringContainsString( 'href="#las-card-' . $slug . '"', $html, 'the nav links to ' . $slug );
			self::assertStringContainsString( 'name="antispam-save-' . $slug . '"', $html, 'the card has its own save button' );
		}

		self::assertStringContainsString( '<details class="las-details">', $html, 'telemetry is collapsed by default' );
		self::assertStringContainsString( 'Score 0 to 100', $html, 'the score ladder is explained in words' );
	}

	/**
	 * Settings page over the mocked option store.
	 *
	 * @return SettingsPage
	 */
	private function page(): SettingsPage {
		return new SettingsPage( new WpSettingsRepository(), new WpTranslator() );
	}
}
