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
	 * A valid fail mode survives, and non-array input does not break the callback.
	 *
	 * @return void
	 */
	public function test_sanitize_accepts_valid_mode_and_ignores_garbage(): void {
		$page = $this->page();

		self::assertSame( FailMode::FailClosed->value, $page->sanitize( array( SettingKey::FailMode->value => 'fail_closed' ) )[ SettingKey::FailMode->value ] );
		self::assertSame( FailMode::FailOpen->value, $page->sanitize( 'not-an-array' )[ SettingKey::FailMode->value ] );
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
		// One top-level Anti-Spam menu, not four rows under Settings (the sibling pages hang off it).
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
		Functions\expect( 'submit_button' )->once();
		Functions\when( 'selected' )->alias(
			static function ( $current, $expected, bool $display = true ): string {
				unset( $display );

				return (string) $current === (string) $expected ? ' selected' : '';
			}
		);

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
	 * Settings page over the mocked option store.
	 *
	 * @return SettingsPage
	 */
	private function page(): SettingsPage {
		return new SettingsPage( new WpSettingsRepository(), new WpTranslator() );
	}
}
