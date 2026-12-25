<?php
/**
 * T8.1 — capability matrix: every privileged action is gated, every public flow is not (docs/TESTING.md).
 *
 * @package AntiSpam\Tests\Security
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Security;

use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Platform\WordPress\Rest\RestController;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use WP_Error;

/**
 * "Who may do this?" must be answerable from code, without reading prose.
 */
final class CapabilityMatrixTest extends WordPressTestCase {

	/**
	 * Installs a fake database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();
	}

	/**
	 * Every REST route declares a permission callback and validated arguments.
	 *
	 * @return void
	 */
	public function test_every_route_is_gated_and_validated(): void {
		$routes = array();

		Functions\when( 'register_rest_route' )->alias(
			static function ( string $restNamespace, string $route, array $args ) use ( &$routes ): bool {
				$routes[ $route ] = $args;

				return true;
			}
		);

		$this->controller()->register();

		self::assertArrayHasKey( '/summary', $routes );
		self::assertArrayHasKey( '/suppressions', $routes );

		foreach ( $routes as $route => $definition ) {
			$definitions = isset( $definition['methods'] ) ? array( $definition ) : $definition;

			foreach ( $definitions as $single ) {
				self::assertArrayHasKey( 'permission_callback', $single, $route . ' must be gated.' );
				self::assertIsCallable( $single['permission_callback'], $route . ' permission callback must be callable.' );
				self::assertArrayHasKey( 'args', $single, $route . ' must declare its arguments.' );

				foreach ( $single['args'] as $name => $argument ) {
					self::assertArrayHasKey( 'sanitize_callback', $argument, $route . ':' . $name . ' needs sanitisation.' );
					self::assertArrayHasKey( 'validate_callback', $argument, $route . ':' . $name . ' needs validation.' );
				}
			}
		}
	}

	/**
	 * The permission callback follows `manage_options` and returns a 403 error otherwise.
	 *
	 * @return void
	 */
	public function test_permission_callback_follows_capability(): void {
		$controller = $this->controller();

		Functions\when( 'current_user_can' )->justReturn( true );

		self::assertTrue( $controller->canManage() );

		Functions\when( 'current_user_can' )->justReturn( false );

		$denied = $controller->canManage();

		self::assertInstanceOf( WP_Error::class, $denied );
		self::assertSame( 'antispam_forbidden', $denied->get_error_code() );
		self::assertSame( 403, $denied->get_error_data()['status'] );
	}

	/**
	 * The settings screen refuses to render without the capability.
	 *
	 * @return void
	 */
	public function test_settings_screen_requires_capability(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'wp_die' )->once()->andThrow( new \RuntimeException( 'wp_die' ) );

		$page    = new SettingsPage( new WpSettingsRepository(), new WpTranslator() );
		$stopped = false;

		try {
			$page->render();
		} catch ( \RuntimeException $exception ) {
			$stopped = true;
		}

		self::assertTrue( $stopped );
	}

	/**
	 * Public guards never ask for a capability: they must work for logged-out visitors.
	 *
	 * @return void
	 */
	public function test_public_guards_do_not_require_login(): void {
		Functions\expect( 'current_user_can' )->never();

		$source = (string) \file_get_contents( \dirname( __DIR__, 2 ) . '/src/Platform/WordPress/Hook/CommentGuard.php' );

		self::assertStringNotContainsString( 'current_user_can', $source );
		self::assertStringNotContainsString( 'is_user_logged_in', $source );
	}

	/**
	 * Controller under test.
	 *
	 * @return RestController
	 */
	private function controller(): RestController {
		$clock = new FrozenClock();
		$salt  = 'test-salt';

		return new RestController(
			new WpDecisionLog( $clock, $salt ),
			new WpSuppressionStore( $clock, $salt ),
			new WpRateLimiter( $clock ),
			new WpTranslator()
		);
	}
}
