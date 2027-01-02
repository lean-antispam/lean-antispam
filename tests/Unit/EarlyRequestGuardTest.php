<?php
/**
 * The WordPress half of the early layer: which requests it looks at, and what it reports (P7.5).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\SettingKey as EarlySettingKey;
use AntiSpam\Core\Engine\EarlyFlood;
use AntiSpam\Core\Engine\EarlyLayer;
use AntiSpam\Platform\WordPress\Hook\EarlyRequestGuard;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use AntiSpam\Tests\Support\CountingRateLimiter;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\RecordingEventDispatcher;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * `terminate()` sends the 403 and exits, so it is deliberately the only untested part: everything that
 * decides *whether* a request is refused is exercised here through `handle()` and `run()`.
 */
final class EarlyRequestGuardTest extends WordPressTestCase {

	/**
	 * Server variables this test touched.
	 *
	 * @var array<string,mixed>
	 */
	private array $server = array();

	/**
	 * Remembers `$_SERVER` so a test cannot leak a fake request into the next one.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->server = $_SERVER;

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( false );
	}

	/**
	 * Restores the server variables.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_SERVER = $this->server;

		parent::tearDown();
	}

	/**
	 * Safe methods are skipped before an address is even parsed — the hot path of every page view.
	 *
	 * @return void
	 */
	public function test_a_get_is_not_even_looked_at(): void {
		$this->fakeRequest( 'GET', '203.0.113.9' );

		self::assertNull( $this->guard()->handle() );
	}

	/**
	 * The blog index is a safe method too, cookie or no cookie.
	 *
	 * @return void
	 */
	public function test_the_front_page_is_not_looked_at(): void {
		$this->fakeRequest( 'GET', '203.0.113.9', '/' );

		self::assertNull( $this->guard()->handle() );
	}

	/**
	 * A listed address posting is the case the layer exists for.
	 *
	 * @return void
	 */
	public function test_a_listed_address_posting_is_refused(): void {
		$this->fakeRequest( 'POST', '203.0.113.9', '/wp-comments-post.php' );

		$verdict = $this->guard()->handle();

		self::assertNotNull( $verdict );
		self::assertTrue( $verdict->isEnforced() );
	}

	/**
	 * With the switch off nothing is refused, but the decision is still reported.
	 *
	 * @return void
	 */
	public function test_observation_mode_reports_without_refusing(): void {
		$this->fakeRequest( 'POST', '203.0.113.9', '/wp-comments-post.php' );

		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::EarlyListDeny, SettingValue::fromBool( false ) );

		$events = new RecordingEventDispatcher();

		$this->guard( $settings, $events )->run();

		self::assertSame( array( 'early.denied' ), $events->names() );
		self::assertSame( 'early_listed', $events->events[0][1]['reason'] );
		self::assertFalse( $events->events[0][1]['enforced'] );
	}

	/**
	 * Admin, cron and AJAX requests are none of the layer's business.
	 *
	 * @return void
	 */
	public function test_admin_cron_and_ajax_are_skipped(): void {
		$this->fakeRequest( 'POST', '203.0.113.9' );

		Functions\when( 'is_admin' )->justReturn( true );
		self::assertNull( $this->guard()->handle(), 'admin' );

		Functions\when( 'is_admin' )->justReturn( false );
		Functions\when( 'wp_doing_ajax' )->justReturn( true );
		self::assertNull( $this->guard()->handle(), 'ajax' );

		Functions\when( 'wp_doing_ajax' )->justReturn( false );
		Functions\when( 'wp_doing_cron' )->justReturn( true );
		self::assertNull( $this->guard()->handle(), 'cron' );
	}

	/**
	 * A request with no usable address is passed through, never guessed at.
	 *
	 * @return void
	 */
	public function test_a_request_without_a_usable_address_is_passed_through(): void {
		$_SERVER['REQUEST_METHOD'] = 'POST';
		unset( $_SERVER['REMOTE_ADDR'] );

		self::assertNull( $this->guard()->handle() );

		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';

		self::assertNull( $this->guard()->handle() );
	}

	/**
	 * With the flood layer wired, the guard counts repeated posts and reports the spent window.
	 *
	 * @return void
	 */
	public function test_the_guard_reports_a_spent_flood_window(): void {
		$this->fakeRequest( 'POST', '203.0.113.9', '/wp-comments-post.php' );
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0';

		$settings = new InMemorySettingsRepository();
		$settings->set( EarlySettingKey::EarlyFloodLimit, SettingValue::fromInt( 2 ) );
		$settings->set( EarlySettingKey::EarlyFloodWindow, SettingValue::fromInt( 60 ) );

		$limiter = new CountingRateLimiter();
		$guard   = new EarlyRequestGuard(
			new EarlyLayer(
				new ArrayDatasetProvider( array( EarlyLayer::DATASET => array( 'ip' => array( '198.51.100.1' ) ) ) ),
				$settings
			),
			new RecordingEventDispatcher(),
			new EarlyFlood( $limiter, $settings )
		);

		self::assertNull( $guard->handle(), 'first request' );
		self::assertNull( $guard->handle(), 'second request' );

		$verdict = $guard->handle();

		self::assertNotNull( $verdict );
		self::assertTrue( $verdict->isDenied() );
		self::assertSame( 429, $verdict->httpStatus() );
		// The third request is the one that crosses the limit, so it is written and refused; everything
		// after it is refused without a write (ADR-107).
		self::assertSame( 3, $limiter->consumed );
	}

	/**
	 * Builds the guard under test.
	 *
	 * @param InMemorySettingsRepository|null $settings Settings.
	 * @param RecordingEventDispatcher|null   $events Event sink.
	 * @return EarlyRequestGuard
	 */
	private function guard(
		?InMemorySettingsRepository $settings = null,
		?RecordingEventDispatcher $events = null
	): EarlyRequestGuard {
		return new EarlyRequestGuard(
			new EarlyLayer(
				new ArrayDatasetProvider( array( EarlyLayer::DATASET => array( 'ip' => array( '203.0.113.9' ) ) ) ),
				$settings ?? new InMemorySettingsRepository()
			),
			$events ?? new RecordingEventDispatcher()
		);
	}

	/**
	 * Fakes the request WordPress would be serving.
	 *
	 * @param string $method HTTP method.
	 * @param string $ip Client address.
	 * @param string $uri Request URI.
	 * @return void
	 */
	private function fakeRequest( string $method, string $ip, string $uri = '/' ): void {
		$_SERVER['REQUEST_METHOD'] = $method;
		$_SERVER['REMOTE_ADDR']    = $ip;
		$_SERVER['REQUEST_URI']    = $uri;
	}
}
