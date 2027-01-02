<?php
/**
 * Unit tests for the flood window: read before write, never on a good bot (P7.5, ADR-107).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\EarlyRequest;
use AntiSpam\Core\Domain\EarlyVerdict;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\EarlyFlood;
use AntiSpam\Tests\Support\CountingRateLimiter;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * The numbers asserted here are the whole point of the layer: writes are bounded by the limit, and
 * everything that must not be counted costs no limiter call at all.
 */
final class EarlyFloodTest extends TestCase {

	/**
	 * A browser user agent, so the good-bot gate does not fire.
	 */
	private const BROWSER = 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0';

	/**
	 * The window is spent after the limit, and the spent window stops costing writes.
	 *
	 * @return void
	 */
	public function test_writes_stop_once_the_window_is_spent(): void {
		$limiter = new CountingRateLimiter();
		$flood   = $this->flood( $limiter );

		$verdicts = array();

		for ( $i = 0; $i < 25; $i++ ) {
			$verdicts[] = $flood->assess( $this->post( '203.0.113.9' ) );
		}

		$denied = \count( \array_filter( $verdicts, static fn ( $verdict ): bool => $verdict->isDenied() ) );

		self::assertSame( 5, $denied, 'five of twenty-five requests are over a window of twenty' );
		self::assertSame( 21, $limiter->consumed, 'a spent window must not keep writing: limit + 1 at most' );
		self::assertSame( 25, $limiter->peeks );
	}

	/**
	 * Refusal is a refusal to retry now, not a permanent ban: 429 with a Retry-After.
	 *
	 * @return void
	 */
	public function test_the_refusal_is_a_429_with_a_retry_after(): void {
		$flood = $this->flood( new CountingRateLimiter() );

		$verdict = EarlyVerdict::allow();

		for ( $i = 0; $i < 21; $i++ ) {
			$verdict = $flood->assess( $this->post( '203.0.113.9' ) );
		}

		self::assertTrue( $verdict->isDenied() );
		self::assertSame( Reason::EarlyFlood, $verdict->reason() );
		self::assertSame( 429, $verdict->httpStatus() );
		self::assertGreaterThanOrEqual( 1, $verdict->retryAfterSeconds() );
		self::assertFalse( $verdict->isEnforced(), 'the default is log only (decision B)' );
	}

	/**
	 * The operator's switch turns the same decision into an enforced one.
	 *
	 * @return void
	 */
	public function test_the_operator_can_enforce_the_window(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::EarlyFloodMode, SettingValue::fromString( 'deny' ) );

		$flood = $this->flood( new CountingRateLimiter(), $settings );

		$verdict = EarlyVerdict::allow();

		for ( $i = 0; $i < 21; $i++ ) {
			$verdict = $flood->assess( $this->post( '203.0.113.9' ) );
		}

		self::assertTrue( $verdict->isDenied() );
		self::assertTrue( $verdict->isEnforced() );
	}

	/**
	 * Safe methods are not counted at all — no limiter call, no window, no write.
	 *
	 * @return void
	 */
	public function test_safe_methods_cost_nothing(): void {
		$limiter = new CountingRateLimiter();

		for ( $i = 0; $i < 50; $i++ ) {
			self::assertFalse( $this->flood( $limiter )->assess( $this->post( '203.0.113.9', 'GET' ) )->isDenied() );
		}

		self::assertSame( 0, $limiter->consumed );
		self::assertSame( 0, $limiter->peeks );
	}

	/**
	 * Signed-in visitors and moderators are never throttled.
	 *
	 * @return void
	 */
	public function test_signed_in_visitors_and_moderators_are_exempt(): void {
		$limiter = new CountingRateLimiter();
		$flood   = $this->flood( $limiter );

		self::assertFalse(
			$flood->assess( new EarlyRequest( IpAddress::fromString( '203.0.113.9' ), 'POST', true, false ) )->isDenied()
		);
		self::assertFalse(
			$flood->assess( new EarlyRequest( IpAddress::fromString( '203.0.113.9' ), 'POST', true, true ) )->isDenied()
		);
		self::assertSame( 0, $limiter->peeks );
	}

	/**
	 * A declared crawler never spends the budget, and a browser still does.
	 *
	 * @return void
	 */
	public function test_a_declared_crawler_is_not_counted(): void {
		$limiter = new CountingRateLimiter();
		$flood   = $this->flood( $limiter );

		$agent = UserAgent::fromString( 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)' );

		for ( $i = 0; $i < 50; $i++ ) {
			$verdict = $flood->assess(
				new EarlyRequest( IpAddress::fromString( '203.0.113.9' ), 'POST', false, false, '/', $agent )
			);

			self::assertFalse( $verdict->isDenied() );
		}

		self::assertSame( 0, $limiter->consumed );

		$flood->assess( $this->post( '203.0.113.9' ) );

		self::assertSame( 1, $limiter->consumed, 'a browser is still counted' );
	}

	/**
	 * One IPv6 subscriber is one /64, so rotating the interface address does not reset the window.
	 *
	 * @return void
	 */
	public function test_an_ipv6_subscriber_shares_one_window(): void {
		$limiter = new CountingRateLimiter();
		$flood   = $this->flood( $limiter );
		$verdict = EarlyVerdict::allow();

		for ( $i = 1; $i <= 21; $i++ ) {
			$verdict = $flood->assess( $this->post( '2001:db8:0:1::' . \dechex( $i ) ) );
		}

		self::assertTrue( $verdict->isDenied() );
		self::assertSame( 21, $limiter->consumed );
	}

	/**
	 * A limiter that throws must not refuse anybody.
	 *
	 * @return void
	 */
	public function test_a_broken_limiter_fails_open(): void {
		self::assertFalse(
			$this->flood( new CountingRateLimiter( true ) )->assess( $this->post( '203.0.113.9' ) )->isDenied()
		);
	}

	/**
	 * A route rule replaces the site-wide window for that path only.
	 *
	 * @return void
	 */
	public function test_a_route_rule_tightens_one_path(): void {
		$policy = EarlyPolicy::fromArray(
			array(
				'routes' => array(
					array(
						'path'   => '/checkout',
						'limit'  => 2,
						'window' => 60,
					),
				),
			)
		)->unwrap();
		$flood  = $this->flood( new CountingRateLimiter() );

		$verdict = EarlyVerdict::allow();

		for ( $i = 0; $i < 3; $i++ ) {
			$verdict = $flood->assess( $this->post( '203.0.113.9', 'POST', '/checkout' ), $policy );
		}

		self::assertTrue( $verdict->isDenied(), 'three requests on a rule of two' );

		// The site-wide window is untouched by the route rule.
		self::assertFalse( $flood->assess( $this->post( '203.0.113.9', 'POST', '/other' ), $policy )->isDenied() );
	}

	/**
	 * An address the owner vouches for never spends the budget.
	 *
	 * @return void
	 */
	public function test_an_owner_allowed_address_is_exempt(): void {
		$policy  = EarlyPolicy::fromArray( array( 'allowIps' => array( '203.0.113.9' ) ) )->unwrap();
		$limiter = new CountingRateLimiter();
		$flood   = $this->flood( $limiter );

		for ( $i = 0; $i < 30; $i++ ) {
			self::assertFalse( $flood->assess( $this->post( '203.0.113.9' ), $policy )->isDenied() );
		}

		self::assertSame( 0, $limiter->consumed );
	}

	/**
	 * Hard mode refuses a page view only after the window is gone — never for a fresh address.
	 *
	 * @return void
	 */
	public function test_hard_mode_refuses_a_spent_window_only(): void {
		$policy = EarlyPolicy::fromArray( array( 'hardMode' => true ) )->unwrap();
		$flood  = $this->flood( new CountingRateLimiter() );

		self::assertFalse( $flood->assess( $this->post( '198.51.100.7', 'GET' ), $policy )->isDenied() );

		for ( $i = 0; $i < 21; $i++ ) {
			$flood->assess( $this->post( '198.51.100.7' ), $policy );
		}

		$verdict = $flood->assess( $this->post( '198.51.100.7', 'GET' ), $policy );

		self::assertTrue( $verdict->isDenied() );
		self::assertTrue( $verdict->isEnforced() );
	}

	/**
	 * Builds the layer with a five-request window, so a test stays short.
	 *
	 * @param CountingRateLimiter             $limiter Counter.
	 * @param InMemorySettingsRepository|null $settings Settings.
	 * @return EarlyFlood
	 */
	private function flood( CountingRateLimiter $limiter, ?InMemorySettingsRepository $settings = null ): EarlyFlood {
		$settings ??= new InMemorySettingsRepository();
		$settings->set( SettingKey::EarlyFloodLimit, SettingValue::fromInt( 20 ) );
		$settings->set( SettingKey::EarlyFloodWindow, SettingValue::fromInt( 60 ) );

		return new EarlyFlood( $limiter, $settings );
	}

	/**
	 * An anonymous request from an address.
	 *
	 * @param string $ip Address.
	 * @param string $method HTTP method.
	 * @param string $path Request path.
	 * @return EarlyRequest
	 */
	private function post( string $ip, string $method = 'POST', string $path = '/wp-comments-post.php' ): EarlyRequest {
		return new EarlyRequest(
			IpAddress::fromString( $ip ),
			$method,
			false,
			false,
			$path,
			UserAgent::fromString( self::BROWSER )
		);
	}
}
