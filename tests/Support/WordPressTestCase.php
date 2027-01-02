<?php
/**
 * Base test case for WordPress-dependent code: Brain Monkey stubs the platform functions.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Pro\PlanTable;
use Brain\Monkey;
use PHPUnit\Framework\TestCase;

/**
 * No WordPress installation is loaded: every platform function is a mock, which keeps these
 * tests fast and lets us assert exactly which hooks and options were touched.
 */
abstract class WordPressTestCase extends TestCase {

	/**
	 * Options store shared by the stubs.
	 *
	 * @var TestStore|null
	 */
	private ?TestStore $optionStore = null;

	/**
	 * Transients store shared by the stubs.
	 *
	 * @var TestStore|null
	 */
	private ?TestStore $transientStore = null;

	/**
	 * Boots Brain Monkey and the WordPress function stubs.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// ADR-116: without the add-on in this tree, only the tests that need it are skipped.
		AddonPresence::skipIfMissing( $this );

		Monkey\setUp();

		// Every WordPress-dependent test runs as an install with the add-on activated, because that is
		// the build the paid gates exist for (ADR-084). Declared per test rather than once per run, so a
		// test that resets the registry cannot leak that state into the next one.
		if ( AddonPresence::available() ) {
			EntitlementRegistry::declareRows( PlanTable::rows() );
		}

		$this->optionStore    = new TestStore();
		$this->transientStore = new TestStore();

		$options    = $this->optionStore;
		$transients = $this->transientStore;

		Monkey\Functions\when( 'get_option' )->alias(
			static fn ( string $name, $fallback = false ) => $options->get( $name, $fallback )
		);
		Monkey\Functions\when( 'update_option' )->alias(
			static fn ( string $name, $value ): bool => $options->set( $name, $value )
		);
		Monkey\Functions\when( 'add_option' )->alias(
			static fn ( string $name, $value ): bool => $options->add( $name, $value )
		);
		Monkey\Functions\when( 'delete_option' )->alias(
			static fn ( string $name ): bool => $options->delete( $name )
		);
		Monkey\Functions\when( 'get_transient' )->alias(
			static fn ( string $name ) => $transients->get( $name )
		);
		Monkey\Functions\when( 'set_transient' )->alias(
			static fn ( string $name, $value ): bool => $transients->set( $name, $value )
		);
		Monkey\Functions\when( 'delete_transient' )->alias(
			static fn ( string $name ): bool => $transients->delete( $name )
		);
		// `apply_filters` is a pass-through unless a test says otherwise — the free plugin asks an add-on
		// for values (retention ceiling, custom lists, detectors), and "no add-on" means "the default
		// the caller passed", never a fatal (ADR-085, ADR-086).
		Monkey\Functions\when( 'apply_filters' )->alias(
			static fn ( string $hook, mixed $value = null ): mixed => $value
		);
		// Add-ons answer with markup; the free screen filters it on output, and a test asserts the markup.
		Monkey\Functions\when( 'wp_kses_post' )->returnArg();
		Monkey\Functions\when( 'sanitize_text_field' )->alias(
			static fn ( string $value ): string => \trim( \preg_replace( '/[\r\n\t]+/', ' ', $value ) ?? '' )
		);
		Monkey\Functions\when( 'wp_unslash' )->alias( static fn ( $value ) => $value );
		Monkey\Functions\when( '__' )->alias(
			static function ( string $text, string $domain = 'default' ): string {
				unset( $domain );

				return $text;
			}
		);
		Monkey\Functions\when( 'esc_html' )->alias( static fn ( string $text ): string => \htmlspecialchars( $text, \ENT_QUOTES ) );
		Monkey\Functions\when( 'esc_attr' )->alias( static fn ( string $text ): string => \htmlspecialchars( $text, \ENT_QUOTES ) );
		Monkey\Functions\when( 'esc_url' )->alias( static fn ( string $text ): string => $text );
		Monkey\Functions\when( 'esc_sql' )->alias( static fn ( string $text ): string => $text );
		// `WpRequestReader` is the only place that reads the query string, and every screen that reads a
		// flag or a page number goes through it, so the sanitiser is a stub of the base case, not of a test.
		Monkey\Functions\when( 'sanitize_key' )->alias(
			static fn ( string $key ): string => (string) \preg_replace( '/[^a-z0-9_\-]/', '', \strtolower( $key ) )
		);
		// Form helpers: adapters render native WP controls, so the stubs must format like WP does.
		Monkey\Functions\when( 'checked' )->alias(
			static function ( $checked, $current = true ): string {
				return (bool) $checked === (bool) $current ? " checked='checked'" : '';
			}
		);
		Monkey\Functions\when( 'selected' )->alias(
			static function ( $current, $expected ): string {
				return (string) $current === (string) $expected ? ' selected' : '';
			}
		);
		Monkey\Functions\when( 'wp_generate_uuid4' )->justReturn( 'req-0001' );
		Monkey\Functions\when( 'wp_salt' )->justReturn( 'test-salt' );
		// Cron defaults: most tests only need the calls not to explode; cron tests override with expect().
		Monkey\Functions\when( 'home_url' )->justReturn( 'https://example.test/' );
		Monkey\Functions\when( 'plugin_basename' )->returnArg();
		Monkey\Functions\when( 'is_multisite' )->justReturn( false );
		Monkey\Functions\when( 'current_user_can' )->justReturn( true );
		// Who is asking: an anonymous visitor by default. Without this stub a test that reaches
		// `WpRequestFactory::context()` passes only when an earlier test happened to define the function —
		// green locally, red on a clean CI checkout (and the cache's test order is not a contract).
		Monkey\Functions\when( 'is_user_logged_in' )->justReturn( false );
		Monkey\Functions\when( 'get_current_user_id' )->justReturn( 0 );
		Monkey\Functions\when( 'is_admin' )->justReturn( false );
		Monkey\Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Monkey\Functions\when( 'wp_doing_cron' )->justReturn( false );
		Monkey\Functions\when( 'is_ssl' )->justReturn( true );
		// No persistent object cache unless a test says otherwise: the rate limiter and the early-layer
		// report both branch on this, and a test that reaches them must not depend on a previous test.
		Monkey\Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
		// The same two probes the platform layer guards with `function_exists`. Brain Monkey keeps a
		// stubbed function defined for the whole process, so once any test stubs one of these the guard
		// turns true for every test after it — the settings form (`wp_next_scheduled`) and the request
		// factory (`determine_locale`) then blow up in a test that never stubbed them, which is exactly
		// the order-dependent red CI leg. Stubbing both here for every test, with the value the guard
		// falls back to, makes the file order irrelevant.
		Monkey\Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Monkey\Functions\when( 'determine_locale' )->justReturn( 'en_US' );
	}

	/**
	 * Options store used by the stubs.
	 *
	 * @return TestStore
	 */
	protected function options(): TestStore {
		return $this->optionStore ??= new TestStore();
	}

	/**
	 * Transients store used by the stubs.
	 *
	 * @return TestStore
	 */
	protected function transients(): TestStore {
		return $this->transientStore ??= new TestStore();
	}

	/**
	 * Tears Brain Monkey down.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		EntitlementRegistry::reset();
		Monkey\tearDown();
		parent::tearDown();
	}
}
