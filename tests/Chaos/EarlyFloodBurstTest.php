<?php
/**
 * A thousand requests from one address must not become a thousand writes (P7.5, ADR-107).
 *
 * @package AntiSpam\Tests\Chaos
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Chaos;

use AntiSpam\Core\Domain\EarlyRequest;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\EarlyFlood;
use AntiSpam\Tests\Support\CountingRateLimiter;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * The acceptance number from the card, stated as a bound on *work* rather than on behaviour: the first
 * requests are counted, and from then on the flood costs one read each and no write at all. Without
 * that bound the plugin would answer a flood by hammering the options table, which is the outage it
 * was supposed to prevent.
 */
final class EarlyFloodBurstTest extends TestCase {

	/**
	 * One address, a thousand requests, twenty-one writes.
	 *
	 * @return void
	 */
	public function test_a_thousand_requests_cost_at_most_limit_plus_one_writes(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::EarlyFloodLimit, SettingValue::fromInt( 20 ) );
		$settings->set( SettingKey::EarlyFloodWindow, SettingValue::fromInt( 60 ) );

		$limiter = new CountingRateLimiter();
		$flood   = new EarlyFlood( $limiter, $settings );
		$request = new EarlyRequest(
			IpAddress::fromString( '203.0.113.9' ),
			'POST',
			false,
			false,
			'/wp-comments-post.php',
			UserAgent::fromString( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0' )
		);

		$denied = 0;

		for ( $i = 0; $i < 1000; $i++ ) {
			$verdict = $flood->assess( $request );

			if ( $verdict->isDenied() ) {
				++$denied;
			}
		}

		self::assertSame( 21, $limiter->consumed, 'writes are bounded by the limit, not by the flood' );
		self::assertSame( 980, $denied, 'every request after the allowed twenty is refused' );
		self::assertSame( 1000, $limiter->peeks, 'each refused request costs one read' );
	}

	/**
	 * The same flood from a rotating IPv6 interface stays in one window, so it is not a way around the
	 * limit (ADR-107: a /64 is a subscriber).
	 *
	 * @return void
	 */
	public function test_a_rotating_ipv6_address_does_not_reset_the_window(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::EarlyFloodLimit, SettingValue::fromInt( 20 ) );
		$settings->set( SettingKey::EarlyFloodWindow, SettingValue::fromInt( 60 ) );

		$limiter = new CountingRateLimiter();
		$flood   = new EarlyFlood( $limiter, $settings );

		$denied = 0;

		for ( $i = 0; $i < 200; $i++ ) {
			$address = '2001:db8:0:2::' . \dechex( $i );
			$verdict = $flood->assess(
				new EarlyRequest(
					IpAddress::fromString( $address ),
					'POST',
					false,
					false,
					'/wp-comments-post.php',
					UserAgent::fromString( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0' )
				)
			);

			if ( $verdict->isDenied() ) {
				++$denied;
			}
		}

		self::assertSame( 21, $limiter->consumed );
		self::assertSame( 180, $denied );
	}
}
