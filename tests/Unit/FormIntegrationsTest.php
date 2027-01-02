<?php
/**
 * Tests for the form integrations, translator and dispatcher (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Platform\WordPress\Adapter\WpEventDispatcher;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\ElementorFormsGuard;
use AntiSpam\Platform\WordPress\Hook\FluentFormsGuard;
use AntiSpam\Platform\WordPress\Hook\GravityFormsGuard;
use AntiSpam\Platform\WordPress\Hook\LostPasswordGuard;
use AntiSpam\Platform\WordPress\Hook\WpFormsGuard;
use AntiSpam\Platform\WordPress\Support\TranslationKeys;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\RecordingEventDispatcher;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WP_Error;

/**
 * Every integration must be observable without the plugin that owns the hook.
 */
final class FormIntegrationsTest extends WordPressTestCase {

	/**
	 * WPForms: a blocked submission lands in the form's error bag.
	 *
	 * @return void
	 */
	public function test_wpforms_guard_sets_error(): void {
		$wpforms = $this->wpformsDouble();

		Functions\when( 'wpforms' )->justReturn( $wpforms );

		$guard = new WpFormsGuard( $this->pipeline( 90 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() );
		$guard->validate(
			array(
				array(
					'name'  => 'Email',
					'value' => 'bot@example.com',
				),
			),
			array(),
			array( 'id' => 7 )
		);

		self::assertArrayHasKey( 7, $wpforms->process->errors );
		self::assertArrayHasKey( 'header', $wpforms->process->errors[7] );
	}

	/**
	 * WPForms: a clean submission changes nothing, and a missing wpforms() is tolerated.
	 *
	 * @return void
	 */
	public function test_wpforms_guard_allows_clean(): void {
		$wpforms = $this->wpformsDouble();

		Functions\when( 'wpforms' )->justReturn( $wpforms );

		( new WpFormsGuard( $this->pipeline( 0 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() ) )
			->validate(
				array(
					array(
						'name'  => 'Email',
						'value' => 'human@example.com',
					),
				),
				array(),
				array( 'id' => 8 )
			);

		self::assertSame( array(), $wpforms->process->errors );

		Functions\when( 'wpforms' )->justReturn( null );

		( new WpFormsGuard( $this->pipeline( 90 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() ) )
			->validate( array(), array(), array( 'id' => 9 ) );

		self::assertTrue( true );
	}

	/**
	 * Elementor Pro: the record receives a validation error only when blocked.
	 *
	 * @return void
	 */
	public function test_elementor_guard_adds_error(): void {
		$record = new class() {
			/**
			 * Collected errors.
			 *
			 * @var list<string>
			 */
			public array $errors = array();

			/**
			 * Form fields.
			 *
			 * @param string $key Record section to read.
			 * @return array<string,array<string,string>>
			 */
			public function get( string $key ): array {
				return 'fields' === $key ? array(
					'email' => array(
						'id'    => 'email',
						'value' => 'bot@example.com',
					),
				) : array();
			}

			/**
			 * Adds an error.
			 *
			 * @param string $key Error key.
			 * @param string $message Message.
			 * @return void
			 */
			public function add_error( string $key, string $message ): void {
				$this->errors[] = $key;
			}
		};

		( new ElementorFormsGuard( $this->pipeline( 90 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() ) )
			->validate( $record );

		self::assertSame( array( 'antispam_blocked' ), $record->errors );

		( new ElementorFormsGuard( $this->pipeline( 0 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() ) )
			->validate( $record );

		self::assertCount( 1, $record->errors );

		( new ElementorFormsGuard( $this->pipeline( 90 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() ) )
			->validate( null );

		self::assertCount( 1, $record->errors, 'A missing record must not fatal.' );
	}

	/**
	 * Gravity Forms: blocked entries are marked as spam, allowed ones are not.
	 *
	 * @return void
	 */
	public function test_gravity_guard_marks_spam(): void {
		$blocking = new GravityFormsGuard( $this->pipeline( 90 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() );
		$allowing = new GravityFormsGuard( $this->pipeline( 0 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() );

		self::assertTrue(
			$blocking->filter(
				false,
				array(),
				array(
					'email'        => 'bot@example.com',
					'gform_submit' => '7',
				)
			)
		);
		self::assertFalse( $allowing->filter( false, array(), array( 'email' => 'human@example.com' ) ) );
		self::assertTrue( $allowing->filter( true, array(), array() ), 'Already-spam stays spam.' );
	}

	/**
	 * Fluent Forms: the field validator returns a message when blocked.
	 *
	 * @return void
	 */
	public function test_fluent_guard_returns_message(): void {
		$blocking = new FluentFormsGuard( $this->pipeline( 90 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() );
		$allowing = new FluentFormsGuard( $this->pipeline( 0 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() );

		$message = $blocking->validate( null, array( 'name' => 'message' ), array( 'email' => 'bot@example.com' ) );

		self::assertIsString( $message );
		self::assertNotSame( '', $message );

		self::assertSame( array(), $allowing->validate( array(), array( 'name' => 'message' ), array( 'email' => 'human@example.com' ) ) );
	}

	/**
	 * Password reset: blocked requests carry an error, clean ones do not.
	 *
	 * @return void
	 */
	public function test_lost_password_guard(): void {
		$user             = new \stdClass();
		$user->user_email = 'bot@example.com';

		$blocked = ( new LostPasswordGuard( $this->pipeline( 90 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() ) )
			->filter( new WP_Error(), $user );

		self::assertTrue( $blocked->has_errors() );

		$user->user_email = 'human@example.com';

		$allowed = ( new LostPasswordGuard( $this->pipeline( 0 ), $this->requests(), new WpTranslator(), new RecordingEventDispatcher() ) )
			->filter( new WP_Error(), $user );

		self::assertFalse( $allowed->has_errors() );
	}

	/**
	 * Events are re-emitted as WordPress actions with a stable name.
	 *
	 * @return void
	 */
	public function test_event_dispatcher_maps_names(): void {
		Actions\expectDone( 'antispam_decision_made' )->once()->with( array( 'score' => 10 ) );

		( new WpEventDispatcher() )->dispatch( 'decision.made', array( 'score' => 10 ) );

		self::assertTrue( true );
	}

	/**
	 * The translator resolves keys and substitutes placeholders.
	 *
	 * @return void
	 */
	public function test_translator_substitutes_placeholders(): void {
		Functions\when( '__' )->alias(
			static function ( string $text, string $domain = 'default' ): string {
				unset( $domain );

				return 'translated:' . $text;
			}
		);

		$translator = new WpTranslator();

		// The catalogue is generated from the English fallbacks, so `__()` must receive the sentence, not
		// the key — otherwise a shipped `.po` would never match (ADR-110).
		self::assertSame(
			'translated:' . \AntiSpam\Platform\WordPress\Support\TranslationKeys::default( 'guard.blocked' ),
			$translator->t( 'guard.blocked' )
		);
		self::assertSame( 'translated:3 blocked', $translator->t( '%count% blocked', array( 'count' => 3 ) ) );
	}

	/**
	 * With no translation installed the English literal is rendered, not the raw key.
	 *
	 * @return void
	 */
	public function test_translator_falls_back_to_english_when_untranslated(): void {
		Functions\when( '__' )->returnArg( 1 );

		$translator = new WpTranslator();

		self::assertSame( 'Lean-AntiSpam', $translator->t( 'settings.title' ) );
		self::assertSame( 'Save changes', $translator->t( 'settings.save' ) );
		// Unknown keys are not invented: they stay visible instead of silently emptying the screen.
		self::assertSame( 'settings.unknown', $translator->t( 'settings.unknown' ) );
	}

	/**
	 * Every key passed to the translator in src/ exists in the extractable list.
	 *
	 * Missing entries are invisible in unit tests (Brain Monkey stubs `__()`), but on a real site
	 * they render as raw keys — this is how `settings.reputation_key` was found.
	 *
	 * @return void
	 */
	public function test_every_translator_key_is_extractable(): void {
		$keys    = TranslationKeys::keys();
		$root    = \dirname( __DIR__, 2 ) . '/src';
		$missing = array();
		$files   = new \RecursiveIteratorIterator(
			new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS )
		);

		foreach ( $files as $file ) {
			if ( 'php' !== $file->getExtension() ) {
				continue;
			}

			$source = (string) \file_get_contents( $file->getPathname() );

			\preg_match_all( "/->t\(\s*'([a-z][a-z0-9_.]*)'/", $source, $matches );

			foreach ( $matches[1] as $key ) {
				if ( ! \in_array( $key, $keys, true ) ) {
					$missing[] = $key . ' (' . $file->getFilename() . ')';
				}
			}
		}

		self::assertSame( array(), $missing );
	}

	/**
	 * The extractable key list covers the strings the adapter uses.
	 *
	 * @return void
	 */
	public function test_translation_keys_are_extractable(): void {
		$keys = TranslationKeys::keys();

		self::assertContains( 'settings.title', $keys );
		self::assertContains( 'settings.fail_mode.open', $keys );
		self::assertContains( 'guard.blocked', $keys );
		self::assertContains( 'guard.checkout_blocked', $keys );
		self::assertGreaterThanOrEqual( 14, \count( $keys ) );
	}

	/**
	 * WPForms plugin double with a typed error bag.
	 *
	 * @return object{process: object{errors: array<int|string, array<string,string>>}}
	 */
	private function wpformsDouble(): object {
		return new class() {
			/**
			 * Minimal stand-in for the WPForms process object.
			 *
			 * @var object{errors: array<int|string, array<string,string>>}
			 */
			public object $process;

			/**
			 * Builds the double.
			 */
			public function __construct() {
				$this->process = new class() {
					/**
					 * Error bag keyed by form id.
					 *
					 * @var array<int|string, array<string,string>>
					 */
					public array $errors = array();
				};
			}
		};
	}

	/**
	 * Request factory over the frozen clock.
	 *
	 * @return WpRequestFactory
	 */
	private function requests(): WpRequestFactory {
		return new WpRequestFactory( new FrozenClock() );
	}

	/**
	 * Pipeline with a single fixed detector.
	 *
	 * @param int $weight Detector weight.
	 * @return PipelineInterface
	 */
	private function pipeline( int $weight ): PipelineInterface {
		return Pipeline::withDetectors( array( new FixedDetector( DetectorKey::fromString( 'test.fixed' ), $weight, Reason::Honeypot ) ) );
	}
}
