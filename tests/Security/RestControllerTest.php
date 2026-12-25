<?php
/**
 * Tests for the REST callbacks: payloads, validation, throttling (docs/TESTING.md T8.1, T8.4).
 *
 * @package AntiSpam\Tests\Security
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Security;

use AntiSpam\Core\Domain\RateLimitResult;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Rest\RestController;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FixedRateLimiter;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Controllers are thin, but thin code still needs its error paths covered.
 */
final class RestControllerTest extends WordPressTestCase {

	/**
	 * Installs a fake database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();

		Functions\when( 'get_current_user_id' )->justReturn( 7 );
		Functions\when( 'is_email' )->alias( static fn ( string $value ): string|false => \str_contains( $value, '@' ) ? $value : false );
	}

	/**
	 * Summary returns counters and echoes the requested window.
	 *
	 * @return void
	 */
	public function test_summary_returns_counters(): void {
		$response = $this->controller()->summary( new WP_REST_Request( array( 'days' => 7 ) ) );

		self::assertSame( 200, $response->get_status() );
		self::assertSame( 7, $response->get_data()['days'] );
		self::assertSame(
			array(
				'block'  => 3,
				'review' => 1,
			),
			$response->get_data()['actions']
		);
	}

	/**
	 * A missing window falls back to the documented default.
	 *
	 * @return void
	 */
	public function test_summary_defaults_to_thirty_days(): void {
		$response = $this->controller()->summary( new WP_REST_Request( array() ) );

		self::assertSame( 30, $response->get_data()['days'] );
	}

	/**
	 * Suppressing a valid address succeeds and stores a hash.
	 *
	 * @return void
	 */
	public function test_suppress_stores_a_hash(): void {
		$response = $this->controller()->suppress( new WP_REST_Request( array( 'email' => 'vip@example.com' ) ) );

		self::assertInstanceOf( WP_REST_Response::class, $response );
		self::assertTrue( $response->get_data()['suppressed'] );

		$sql = \implode( "\n", $GLOBALS['wpdb']->queries );

		self::assertStringNotContainsString( 'vip@example.com', $sql );
		self::assertStringContainsString( 'subject_hash', $sql );
	}

	/**
	 * An invalid address is rejected with 400, not stored.
	 *
	 * @return void
	 */
	public function test_suppress_rejects_invalid_email(): void {
		$result = $this->controller()->suppress( new WP_REST_Request( array( 'email' => 'not-an-email' ) ) );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'antispam_bad_email', $result->get_error_code() );
		self::assertSame( 400, $result->get_error_data()['status'] );
	}

	/**
	 * Mutations are throttled with a 429 and a retry hint.
	 *
	 * @return void
	 */
	public function test_mutations_are_rate_limited(): void {
		$controller = $this->controller( new FixedRateLimiter( RateLimitResult::denied( 42 ) ) );

		$result = $controller->suppress( new WP_REST_Request( array( 'email' => 'vip@example.com' ) ) );

		self::assertInstanceOf( WP_Error::class, $result );
		self::assertSame( 'antispam_rate_limited', $result->get_error_code() );
		self::assertSame( 429, $result->get_error_data()['status'] );
		self::assertSame( 42, $result->get_error_data()['retry_after'] );

		$unsuppress = $controller->unsuppress( new WP_REST_Request( array( 'email' => 'vip@example.com' ) ) );

		self::assertInstanceOf( WP_Error::class, $unsuppress );
	}

	/**
	 * Removing a suppression reports success.
	 *
	 * @return void
	 */
	public function test_unsuppress_reports_removal(): void {
		$response = $this->controller()->unsuppress( new WP_REST_Request( array( 'email' => 'vip@example.com' ) ) );

		self::assertInstanceOf( WP_REST_Response::class, $response );
		self::assertTrue( $response->get_data()['removed'] );
	}

	/**
	 * Controller under test.
	 *
	 * @param FixedRateLimiter|null $limiter Optional limiter override.
	 * @return RestController
	 */
	private function controller( ?FixedRateLimiter $limiter = null ): RestController {
		$clock = new FrozenClock();
		$salt  = 'test-salt';

		return new RestController(
			new WpDecisionLog( $clock, $salt ),
			new WpSuppressionStore( $clock, $salt ),
			$limiter ?? new FixedRateLimiter( RateLimitResult::allowed( 10 ) ),
			new WpTranslator()
		);
	}
}
