<?php
/**
 * T6.9–T6.12: the REST surface on a real WordPress — route registration, the permission callback,
 * real `WP_REST_Request` validation and the 429 shape the docs promise.
 *
 * The security suite already proves the controller's logic against fakes; what only WordPress can
 * answer is whether the routes are reachable, whether `permission_callback` really runs before the
 * callback, and whether `args` validation turns a bad `days` into a 400 rather than a 200.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Platform\WordPress\Rest\RestController;
use WP_REST_Request;

/**
 * REST routes against the real REST server.
 */
final class RestRoutesTest extends WordPressTestCase {

	/**
	 * Administrators manage the plugin; everybody else does not.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();
	}

	/**
	 * Sends a request through the real REST server (`rest_api_init` included).
	 *
	 * @param string              $method HTTP method.
	 * @param string              $route  Route below the plugin namespace.
	 * @param array<string,mixed> $params Request parameters.
	 * @return \WP_REST_Response
	 */
	private function request( string $method, string $route, array $params = array() ): \WP_REST_Response {
		$request = new WP_REST_Request( $method, '/' . RestController::REST_NAMESPACE . $route );

		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}

		$response = \rest_do_request( $request );

		// The server converts a WP_Error into a response before handing it back; anything else means
		// the request never reached the route.
		self::assertInstanceOf( \WP_REST_Response::class, $response );

		return $response;
	}

	/**
	 * Both routes exist and neither is reachable without a permission callback (T6.9).
	 *
	 * A route registered without one is the classic WordPress security defect: the security suite
	 * cannot see it, because it tests the class, not the registration.
	 *
	 * @return void
	 */
	public function test_both_routes_are_registered_with_a_permission_callback(): void {
		$routes = \rest_get_server()->get_routes();

		foreach ( array( '/antispam/v1/summary', '/antispam/v1/suppressions' ) as $route ) {
			self::assertArrayHasKey( $route, $routes, "the {$route} route is not registered" );

			foreach ( $routes[ $route ] as $handler ) {
				self::assertArrayHasKey( 'permission_callback', $handler, "{$route} has a handler without permission_callback" );
				self::assertIsCallable( $handler['permission_callback'], "{$route} has a permission_callback that is not callable" );
			}
		}
	}

	/**
	 * An anonymous visitor and a subscriber are refused with 403 (T6.10).
	 *
	 * @return void
	 */
	public function test_anonymous_and_subscriber_are_forbidden(): void {
		\wp_set_current_user( 0 );

		$anonymous = $this->request( 'GET', '/summary' );

		self::assertSame( 403, $anonymous->get_status(), 'an anonymous visitor was not refused' );
		self::assertSame( 'antispam_forbidden', $anonymous->get_data()['code'] ?? null );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$subscriber = $this->request( 'GET', '/summary' );

		self::assertSame( 403, $subscriber->get_status(), 'a subscriber was not refused' );
		self::assertSame( 'antispam_forbidden', $subscriber->get_data()['code'] ?? null );
	}

	/**
	 * An administrator gets the counters, and `days` goes through WordPress validation (T6.11).
	 *
	 * @return void
	 */
	public function test_admin_gets_the_summary_and_days_is_validated(): void {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$default = $this->request( 'GET', '/summary' );

		self::assertSame( 200, $default->get_status() );
		self::assertSame( 30, $default->get_data()['days'] ?? null, 'the documented default of 30 days did not apply' );
		self::assertIsArray( $default->get_data()['actions'] ?? null, 'the summary carries no counters' );

		$week = $this->request( 'GET', '/summary', array( 'days' => 7 ) );

		self::assertSame( 200, $week->get_status() );
		self::assertSame( 7, $week->get_data()['days'] ?? null );

		// Out of the declared 1..365 range: WordPress must refuse it, not clamp it silently. The code
		// is `rest_invalid_param` (the route's own validate_callback is what rejects the value), not
		// `rest_out_of_bounds` — that one only appears when no callback is registered.
		$out_of_range = $this->request( 'GET', '/summary', array( 'days' => 4000 ) );

		self::assertSame( 400, $out_of_range->get_status(), 'a days value outside 1..365 was accepted' );
		self::assertSame( 'rest_invalid_param', $out_of_range->get_data()['code'] ?? null );
	}

	/**
	 * POST suppresses, DELETE unsuppresses, and a bad address never reaches the store (T6.12).
	 *
	 * @return void
	 */
	public function test_suppress_writes_a_row_and_a_bad_email_is_refused(): void {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$table = MigrationRunner::table( 'suppressions' );

		$created = $this->request( 'POST', '/suppressions', array( 'email' => 'angry@example.com' ) );

		self::assertSame( 200, $created->get_status(), 'suppress refused: ' . \wp_json_encode( $created->get_data() ) );
		self::assertTrue( $created->get_data()['suppressed'] ?? false );
		self::assertSame( 1, $this->row_count( $table ), 'the suppression was not stored in the real table' );

		$removed = $this->request( 'DELETE', '/suppressions', array( 'email' => 'angry@example.com' ) );

		self::assertSame( 200, $removed->get_status() );
		self::assertTrue( $removed->get_data()['removed'] ?? false );

		$invalid = $this->request( 'POST', '/suppressions', array( 'email' => 'not-an-email' ) );

		self::assertSame( 400, $invalid->get_status(), 'an invalid address was accepted' );

		$missing = $this->request( 'POST', '/suppressions' );

		self::assertSame( 400, $missing->get_status(), 'a missing required parameter was accepted' );

		self::assertSame( 1, $this->row_count( $table ), 'a refused request still wrote a row' );
	}

	/**
	 * Twenty suppressed addresses per minute, then 429 with `retry_after` (T6.13).
	 *
	 * The policy is `RateLimitPolicy( 20, 60 )` keyed by user + bucket; the counter lives in a real
	 * option row, so this also proves the limiter survives a real `$wpdb` round trip.
	 *
	 * @return void
	 */
	public function test_the_twenty_first_suppression_in_a_minute_is_rate_limited(): void {
		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		for ( $i = 1; $i <= 20; $i++ ) {
			$response = $this->request( 'POST', '/suppressions', array( 'email' => "visitor{$i}@example.com" ) );
			self::assertSame( 200, $response->get_status(), "request {$i} was refused before the limit: " . \wp_json_encode( $response->get_data() ) );
		}

		$limited = $this->request( 'POST', '/suppressions', array( 'email' => 'visitor21@example.com' ) );

		self::assertSame( 429, $limited->get_status(), 'the 21st suppression in a minute was not rate limited' );

		$data = $limited->get_data();

		self::assertIsArray( $data );
		self::assertSame( 'antispam_rate_limited', $data['code'] ?? null );
		self::assertSame( 429, $data['data']['status'] ?? null );
		self::assertGreaterThan( 0, $data['data']['retry_after'] ?? 0, 'the 429 carries no Retry-After hint' );
		self::assertLessThanOrEqual( 60, $data['data']['retry_after'] ?? 0 );
	}
}
