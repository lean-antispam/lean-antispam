<?php
/**
 * F3: login throttling on a real WordPress — the promise `readme.txt` makes about "login".
 *
 * The unit suite cannot answer the questions that matter here: does the limiter really write one
 * option row per window, does `wp_authenticate()` return our error before core hands a session out,
 * and does a site that switched the option off write nothing at all. Everything below drives the
 * real hooks, the real options table and the real password hashing.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\LoginGuard;
use AntiSpam\Tests\Support\FrozenClock;
use WP_Error;
use WP_User;

/**
 * `authenticate` is the only place a failed login can be stopped, so that is what is tested.
 */
final class LoginGuardTest extends WordPressTestCase {

	/**
	 * A public, non-loopback address: the guard must never see "this machine" here.
	 *
	 * @var string
	 */
	private const ATTACKER = '203.0.113.7';

	/**
	 * A second public address, used to prove one blocked client does not block the world.
	 *
	 * @var string
	 */
	private const VISITOR = '198.51.100.9';

	/**
	 * Clock shared by the limiter and the guard, so a window rolls over in a test without waiting.
	 *
	 * @var FrozenClock|null
	 */
	private ?FrozenClock $clock = null;

	/**
	 * Address the next request "comes from".
	 *
	 * @var string
	 */
	private string $address = self::ATTACKER;

	/**
	 * Builds the clock and points the request at a public address.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->clock            = new FrozenClock();
		$_SERVER['REMOTE_ADDR'] = $this->address;
	}

	/**
	 * Puts the address back: a leaked superglobal silently changes the next test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$this->address          = self::ATTACKER;

		parent::tear_down();
	}

	/**
	 * Ten attempts pass and the eleventh is refused — the limit is the promise, not an estimate.
	 *
	 * @return void
	 */
	public function test_eleven_attempts_from_one_address_are_throttled(): void {
		$guard = $this->guard();

		for ( $attempt = 1; $attempt <= LoginGuard::LIMIT; $attempt++ ) {
			self::assertNull( $guard->check( null, 'admin', 'guess-' . $attempt ), 'attempt ' . $attempt . ' must be allowed' );
		}

		$refused = $guard->check( null, 'admin', 'guess-11' );

		self::assertInstanceOf( WP_Error::class, $refused, 'the eleventh attempt must be refused' );
		self::assertSame( 'antispam_login_throttled', $refused->get_error_code() );
	}

	/**
	 * The refusal must not say whether that login exists: a distinctive answer is a user enumeration
	 * oracle, which is worse than the brute force it prevents.
	 *
	 * @return void
	 */
	public function test_the_refusal_says_nothing_about_the_login(): void {
		$guard = $this->guard();

		for ( $attempt = 1; $attempt <= LoginGuard::LIMIT; $attempt++ ) {
			$guard->check( null, 'unlikely-login-name', 'x' );
		}

		$refused = $guard->check( null, 'unlikely-login-name', 'x' );

		self::assertInstanceOf( WP_Error::class, $refused );

		$message = $refused->get_error_message();

		self::assertStringNotContainsString( 'unlikely-login-name', $message );
		self::assertStringContainsString( 'Too many login attempts', $message );
	}

	/**
	 * A successful login proves the address is not an attacker, so its strikes stop counting.
	 *
	 * @return void
	 */
	public function test_a_successful_login_clears_the_counter(): void {
		$guard = $this->guard();
		$guard->register();

		for ( $attempt = 1; $attempt < LoginGuard::LIMIT; $attempt++ ) {
			$guard->check( null, 'admin', 'typo' );
		}

		// `wp_login` fires after the session is created: this is the real reset path, not a stub.
		\do_action( 'wp_login', 'admin', new WP_User( 1 ) );

		for ( $attempt = 1; $attempt <= LoginGuard::LIMIT; $attempt++ ) {
			self::assertNull( $guard->check( null, 'admin', 'typo' ), 'attempt ' . $attempt . ' after a successful login must be allowed' );
		}
	}

	/**
	 * Nobody is locked out forever: once the window rolls over the address is welcome again.
	 *
	 * @return void
	 */
	public function test_a_throttled_address_recovers_when_the_window_ends(): void {
		$guard = $this->guard();

		for ( $attempt = 1; $attempt <= LoginGuard::LIMIT; $attempt++ ) {
			$guard->check( null, 'admin', 'guess' );
		}

		self::assertInstanceOf( WP_Error::class, $guard->check( null, 'admin', 'guess' ) );

		$this->clock()->advance( LoginGuard::WINDOW + 1 );

		self::assertNull( $guard->check( null, 'admin', 'guess' ), 'the new window must start from zero' );
	}

	/**
	 * One address burning through its budget must not touch a visitor on another one.
	 *
	 * @return void
	 */
	public function test_another_address_is_unaffected(): void {
		$guard = $this->guard();

		for ( $attempt = 1; $attempt <= LoginGuard::LIMIT; $attempt++ ) {
			$guard->check( null, 'admin', 'guess' );
		}

		self::assertInstanceOf( WP_Error::class, $guard->check( null, 'admin', 'guess' ) );

		$_SERVER['REMOTE_ADDR'] = self::VISITOR;

		self::assertNull( $guard->check( null, 'admin', 'guess' ) );
	}

	/**
	 * The setting is the escape hatch for a site behind one address (an office, a proxy): with it off
	 * the guard is inert — no refusal and not a single limiter row.
	 *
	 * @return void
	 */
	public function test_switching_the_setting_off_makes_the_guard_inert(): void {
		( new WpSettingsRepository() )->set( SettingKey::LoginGuard, SettingValue::fromBool( false ) );

		$guard = $this->guard();

		for ( $attempt = 1; $attempt <= LoginGuard::LIMIT * 3; $attempt++ ) {
			self::assertNull( $guard->check( null, 'admin', 'guess-' . $attempt ), 'attempt ' . $attempt . ' must pass while the guard is off' );
		}

		self::assertSame( 0, $this->bucket_rows(), 'nothing may be counted while the guard is off' );
	}

	/**
	 * A request that authenticated before this guard ran is never turned into a failure: cookie and
	 * application-password logins must not be throttled by an address that is being attacked.
	 *
	 * @return void
	 */
	public function test_an_already_authenticated_request_is_never_refused(): void {
		$guard = $this->guard();

		for ( $attempt = 1; $attempt <= LoginGuard::LIMIT; $attempt++ ) {
			$guard->check( null, 'admin', 'guess' );
		}

		$user = new WP_User( 1 );

		self::assertSame( $user, $guard->check( $user, 'admin', 'guess' ) );
	}

	/**
	 * The end-to-end path: registered on `authenticate`, a real wrong password is refused with our
	 * error once the budget is gone, and a real right password still signs in.
	 *
	 * @return void
	 */
	public function test_a_real_login_works_and_a_real_brute_force_is_stopped(): void {
		$login = 'subscriber-' . \wp_generate_password( 6, false );

		self::factory()->user->create(
			array(
				'user_login' => $login,
				'user_pass'  => 'correct-horse',
			)
		);

		$this->guard()->register();

		// A correct password on attempt one still returns a user, not an error.
		self::assertInstanceOf( WP_User::class, \wp_authenticate( $login, 'correct-horse' ) );

		for ( $attempt = 1; $attempt <= LoginGuard::LIMIT; $attempt++ ) {
			\wp_authenticate( $login, 'wrong-' . $attempt );
		}

		$refused = \wp_authenticate( $login, 'wrong-again' );

		self::assertInstanceOf( WP_Error::class, $refused );
		self::assertSame( 'antispam_login_throttled', $refused->get_error_code() );
	}

	/**
	 * Clock shared by every limiter built in a test.
	 *
	 * @return FrozenClock
	 */
	private function clock(): FrozenClock {
		return $this->clock ??= new FrozenClock();
	}

	/**
	 * Guard wired the way `PlatformBootstrap::attach()` wires it.
	 *
	 * @return LoginGuard
	 */
	private function guard(): LoginGuard {
		$clock = $this->clock();

		return new LoginGuard(
			new WpRateLimiter( $clock ),
			new WpRequestFactory( $clock ),
			new WpTranslator( 'lean-antispam' ),
			new WpSettingsRepository()
		);
	}

	/**
	 * Rate-limit rows in the options table: the guard's only footprint.
	 *
	 * @return int
	 */
	private function bucket_rows(): int {
		global $wpdb;

		$like = $wpdb->esc_like( WpRateLimiter::PREFIX ) . '%';

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- the table name comes from $wpdb; the pattern is bound.
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $like ) );
	}
}
