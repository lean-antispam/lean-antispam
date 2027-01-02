<?php
/**
 * T8.8 — secrets are masked, never echoed back and never logged (docs/TESTING.md).
 *
 * @package AntiSpam\Tests\Security
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Security;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * A key that leaks into HTML, an export or a debug log is a key that must be rotated.
 */
final class SecretsTest extends WordPressTestCase {

	/**
	 * The stored key is rendered as a placeholder, never in plain text.
	 *
	 * @return void
	 */
	public function test_stored_key_is_masked(): void {
		$secret = 'abcdefghijklmnop12345678';

		$this->options()->set(
			WpSettingsRepository::OPTION,
			array( SettingKey::ReputationApiKey->value => $secret )
		);

		Functions\expect( 'settings_fields' )->once();
		Functions\when( 'selected' )->justReturn( '' );
		Functions\when( 'submit_button' )->justReturn( '' );
		// Guarded by `function_exists` in SettingsPage::nextPurge(): a stub defined by any earlier test
		// keeps the function alive for the whole process, so this test must stub it too.
		Functions\when( 'wp_next_scheduled' )->justReturn( false );

		\ob_start();
		( new SettingsPage( new WpSettingsRepository(), new WpTranslator() ) )->render();
		$buffered = \ob_get_clean();
		$html     = \is_string( $buffered ) ? $buffered : '';

		self::assertStringNotContainsString( $secret, $html );
		self::assertStringContainsString( SettingsPage::SECRET_PLACEHOLDER, $html );
	}

	/**
	 * Submitting the placeholder keeps the stored key (no accidental erase).
	 *
	 * @return void
	 */
	public function test_placeholder_keeps_the_existing_key(): void {
		$page  = new SettingsPage( new WpSettingsRepository(), new WpTranslator() );
		$clean = $page->sanitize(
			array(
				SettingsPage::FORM_MARKER           => '1',
				SettingKey::ReputationApiKey->value => SettingsPage::SECRET_PLACEHOLDER,
			)
		);

		self::assertArrayNotHasKey( SettingKey::ReputationApiKey->value, $clean );
	}

	/**
	 * A new key is accepted only if it looks like one; garbage clears it.
	 *
	 * @return void
	 */
	public function test_key_format_is_enforced(): void {
		$page = new SettingsPage( new WpSettingsRepository(), new WpTranslator() );

		self::assertSame(
			'abcdefghijklmnop12345678',
			$page->sanitize(
				array(
					SettingsPage::FORM_MARKER           => '1',
					SettingKey::ReputationApiKey->value => 'abcdefghijklmnop12345678',
				)
			)[ SettingKey::ReputationApiKey->value ]
		);

		self::assertSame(
			'',
			$page->sanitize(
				array(
					SettingsPage::FORM_MARKER           => '1',
					SettingKey::ReputationApiKey->value => 'short',
				)
			)[ SettingKey::ReputationApiKey->value ]
		);

		self::assertSame(
			'',
			$page->sanitize(
				array(
					SettingsPage::FORM_MARKER           => '1',
					SettingKey::ReputationApiKey->value => '<script>alert(1)</script>',
				)
			)[ SettingKey::ReputationApiKey->value ]
		);
	}

	/**
	 * Provider identity never contains the key itself, only a fingerprint.
	 *
	 * @return void
	 */
	public function test_provider_identity_is_fingerprinted(): void {
		$secret = 'abcdefghijklmnop12345678';
		$store  = new \AntiSpam\Tests\Support\InMemorySettingsRepository();
		$store->set( SettingKey::ReputationApiKey, SettingValue::fromString( $secret ) );

		$provider = new \AntiSpam\Platform\WordPress\Adapter\WpReputationProvider( $store, new \AntiSpam\Tests\Support\FrozenClock() );

		self::assertStringNotContainsString( $secret, $provider->hashCode() );
		self::assertSame( 8, \strlen( \substr( $provider->hashCode(), \strlen( 'abuseipdb:' ) ) ) );
	}

	/**
	 * Telemetry payloads carry no secret-like keys.
	 *
	 * @return void
	 */
	public function test_event_payloads_carry_no_secrets(): void {
		$source = (string) \file_get_contents( \dirname( __DIR__, 2 ) . '/src/Platform/WordPress/Adapter/WpEventDispatcher.php' );

		self::assertStringNotContainsString( 'ReputationApiKey', $source );
		self::assertStringNotContainsString( 'apiKey', $source );
	}
}
