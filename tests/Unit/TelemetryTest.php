<?php
/**
 * Opt-in usage counters: VO rules, the disabled path and the disclosure gate (T13, ADR-040/059).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\TelemetryEvent;
use AntiSpam\Core\Domain\TelemetryName;
use AntiSpam\Core\Support\NullTelemetry;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTelemetry;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Support\TranslationKeys;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use InvalidArgumentException;

/**
 * The promise this file pins: nothing is counted unless the owner opted in, and nothing that looks
 * like personal data can be attached to an event at all.
 */
final class TelemetryTest extends WordPressTestCase {

	/**
	 * Property keys are slugs, so a caller cannot smuggle free text into a key.
	 *
	 * @return void
	 */
	public function test_property_keys_must_be_slugs(): void {
		$event = TelemetryEvent::of( TelemetryName::Activation );

		self::assertTrue( TelemetryEvent::isValidKey( 'count' ) );
		self::assertFalse( TelemetryEvent::isValidKey( 'Count' ) );
		self::assertFalse( TelemetryEvent::isValidKey( '1count' ) );
		self::assertFalse( TelemetryEvent::isValidKey( 'two words' ) );
		self::assertSame( array(), $event->properties() );
	}

	/**
	 * Keys that name personal data are refused by name, whatever the caller meant.
	 *
	 * @return void
	 */
	public function test_personal_data_keys_are_refused(): void {
		$event = TelemetryEvent::of( TelemetryName::Activation );

		foreach ( array( 'email', 'ip', 'ip_address', 'address', 'author', 'content', 'subject', 'url', 'user_agent', 'hash' ) as $key ) {
			self::assertFalse( TelemetryEvent::isValidKey( $key ), $key . ' must not be telemetry' );

			try {
				$event->with( $key, 'x' );
				self::fail( 'Attaching "' . $key . '" must throw.' );
			} catch ( InvalidArgumentException $exception ) {
				self::assertStringContainsString( 'lowercase slug', $exception->getMessage() );
			}
		}
	}

	/**
	 * A string property cannot carry a comment body.
	 *
	 * @return void
	 */
	public function test_long_strings_are_refused(): void {
		$this->expectException( InvalidArgumentException::class );

		TelemetryEvent::of( TelemetryName::Activation )->with( 'note', \str_repeat( 'a', TelemetryEvent::MAX_STRING + 1 ) );
	}

	/**
	 * Key and value boundaries: 32-character slugs and 100-character strings are allowed, one more
	 * is not, and non-string values are never length-checked.
	 *
	 * @return void
	 */
	public function test_key_and_value_boundaries(): void {
		$event = TelemetryEvent::of( TelemetryName::Activation );

		$longest = \str_repeat( 'a', 32 );
		$tooLong = \str_repeat( 'a', 33 );

		self::assertTrue( TelemetryEvent::isValidKey( $longest ) );
		self::assertFalse( TelemetryEvent::isValidKey( $tooLong ) );
		self::assertTrue( TelemetryEvent::isValidKey( 'a_b_1' ) );
		self::assertFalse( TelemetryEvent::isValidKey( 'a-b' ) );
		self::assertFalse( TelemetryEvent::isValidKey( 'a_b ' ) );

		self::assertSame(
			array( 'note' => \str_repeat( 'x', TelemetryEvent::MAX_STRING ) ),
			$event->with( 'note', \str_repeat( 'x', TelemetryEvent::MAX_STRING ) )->properties()
		);
		self::assertSame( array( 'count' => 7 ), $event->with( 'count', 7 )->properties() );
		self::assertSame( array( 'retried' => false ), $event->with( 'retried', false )->properties() );
		self::assertSame( array( 'count' => 2 ), $event->with( 'count', 1 )->with( 'count', 2 )->properties() );
	}

	/**
	 * An invalid key throws before anything is stored.
	 *
	 * @return void
	 */
	public function test_invalid_key_throws(): void {
		$this->expectException( InvalidArgumentException::class );

		TelemetryEvent::of( TelemetryName::Activation )->with( 'Not a slug', 1 );
	}

	/**
	 * `with()` returns a copy: an event handed to a logger cannot grow afterwards.
	 *
	 * @return void
	 */
	public function test_events_are_immutable(): void {
		$base  = TelemetryEvent::of( TelemetryName::Activation );
		$grown = $base->with( 'count', 3 )->with( 'retried', true );

		self::assertSame( array(), $base->properties() );
		self::assertSame(
			array(
				'count'   => 3,
				'retried' => true,
			),
			$grown->properties()
		);
		self::assertSame( TelemetryName::Activation, $grown->name() );
	}

	/**
	 * The platform-neutral default collects nothing even when called.
	 *
	 * @return void
	 */
	public function test_null_telemetry_never_records(): void {
		$telemetry = new NullTelemetry();

		$telemetry->record( TelemetryEvent::of( TelemetryName::Activation ) );

		self::assertFalse( $telemetry->isEnabled() );
		self::assertSame( 'unset', $this->options()->get( WpTelemetry::OPTION, 'unset' ) );
	}

	/**
	 * Off by default: no option is created, so an install that never opts in leaves no trace.
	 *
	 * @return void
	 */
	public function test_disabled_telemetry_writes_nothing(): void {
		$telemetry = new WpTelemetry( new WpSettingsRepository() );

		$telemetry->record( TelemetryEvent::of( TelemetryName::Activation ) );

		self::assertFalse( $telemetry->isEnabled() );
		self::assertSame( array(), $telemetry->counters() );
		self::assertSame( 'unset', $this->options()->get( WpTelemetry::OPTION, 'unset' ) );
	}

	/**
	 * Opted in: counts aggregate per event name in one non-autoloaded option.
	 *
	 * @return void
	 */
	public function test_enabled_telemetry_counts_events(): void {
		$settings = new WpSettingsRepository();
		$settings->set( SettingKey::TelemetryEnabled, SettingValue::fromBool( true ) );

		$telemetry = new WpTelemetry( $settings );

		$telemetry->record( TelemetryEvent::of( TelemetryName::Activation ) );
		$telemetry->record( TelemetryEvent::of( TelemetryName::Activation ) );

		self::assertTrue( $telemetry->isEnabled() );
		self::assertSame( array( TelemetryName::Activation->value => 2 ), $telemetry->counters() );
		self::assertIsArray( $this->options()->get( WpTelemetry::OPTION ) );
	}

	/**
	 * A counter entry that is not a non-negative int is ignored on read, not trusted.
	 *
	 * @return void
	 */
	public function test_corrupt_counters_are_ignored(): void {
		$this->options()->set(
			WpTelemetry::OPTION,
			array(
				'counts' => array(
					'activation' => 4,
					'bogus'      => 'many',
					'negative'   => -2,
				),
			)
		);

		self::assertSame( array( 'activation' => 4 ), ( new WpTelemetry( new WpSettingsRepository() ) )->counters() );
	}

	/**
	 * Every counted event needs its own sentence on the screen — otherwise it is counted silently.
	 *
	 * @return void
	 */
	public function test_every_event_is_disclosed(): void {
		$strings = TranslationKeys::all();

		foreach ( TelemetryName::cases() as $case ) {
			self::assertArrayHasKey( 'settings.telemetry.' . $case->value, $strings );
		}

		self::assertArrayHasKey( 'settings.telemetry.what', $strings );
		self::assertArrayHasKey( 'settings.telemetry.enabled', $strings );
	}

	/**
	 * The checkbox must round-trip through the sanitizer, and off must be the default.
	 *
	 * @return void
	 */
	public function test_sanitize_reads_the_checkbox(): void {
		$page = new SettingsPage( new WpSettingsRepository(), new WpTranslator() );

		$on  = $page->sanitize(
			array(
				SettingsPage::FORM_MARKER           => '1',
				SettingKey::TelemetryEnabled->value => '1',
			)
		);
		$off = $page->sanitize(
			array(
				SettingsPage::FORM_MARKER           => '1',
				SettingKey::TelemetryEnabled->value => 'garbage',
			)
		);

		self::assertSame( '1', $on[ SettingKey::TelemetryEnabled->value ] );
		self::assertSame( '0', $off[ SettingKey::TelemetryEnabled->value ] );
	}

	/**
	 * Opting out deletes what was recorded instead of leaving it behind (ADR-059).
	 *
	 * @return void
	 */
	public function test_opting_out_deletes_the_counters(): void {
		$settings = new WpSettingsRepository();
		$settings->set( SettingKey::TelemetryEnabled, SettingValue::fromBool( true ) );

		( new WpTelemetry( $settings ) )->record( TelemetryEvent::of( TelemetryName::Activation ) );

		self::assertSame( array( 'activation' => 1 ), ( new WpTelemetry( $settings ) )->counters() );

		$page  = new SettingsPage( $settings, new WpTranslator() );
		$clean = $page->sanitize( array( SettingsPage::FORM_MARKER => '1' ) );

		self::assertSame( '0', $clean[ SettingKey::TelemetryEnabled->value ] );
		self::assertSame( 'unset', $this->options()->get( WpTelemetry::OPTION, 'unset' ) );
	}

	/**
	 * The screen shows the section and the counter it recorded.
	 *
	 * @return void
	 */
	public function test_render_lists_the_recorded_counters(): void {
		$settings = new WpSettingsRepository();
		$settings->set( SettingKey::TelemetryEnabled, SettingValue::fromBool( true ) );

		( new WpTelemetry( $settings ) )->record( TelemetryEvent::of( TelemetryName::Activation ) );

		Functions\when( 'settings_fields' )->justReturn( '' );
		Functions\when( 'submit_button' )->justReturn( '' );
		Functions\when( 'wp_next_scheduled' )->justReturn( false );

		\ob_start();
		( new SettingsPage( $settings, new WpTranslator() ) )->render();
		$buffered = \ob_get_clean();
		$html     = \is_string( $buffered ) ? $buffered : '';

		self::assertStringContainsString( 'telemetry_enabled', $html );
		self::assertStringContainsString( 'checked', $html );
		self::assertStringContainsString( 'activation: 1', $html );
		self::assertStringContainsString( 'sends nothing anywhere', $html );
	}
}
