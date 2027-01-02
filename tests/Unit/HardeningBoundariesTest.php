<?php
/**
 * Boundary tests aimed at surviving mutants (docs/TESTING.md T11, docs/PLAN.md S6).
 *
 * Infection on `src/Core` reported 253 escaped mutants; the bulk of them were off-by-one tweaks
 * (Increment/Decrement), dropped string concatenations and flipped booleans in the breaker, the
 * revision cache, the caching decorator and the address value objects. Each test here asserts an
 * exact value or an exact boundary instead of "it works", which is what those mutants need.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\ReputationRecord;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\CachingReputationProvider;
use AntiSpam\Core\Support\CircuitBreaker;
use AntiSpam\Core\Support\CircuitState;
use AntiSpam\Core\Support\Result;
use AntiSpam\Core\Support\RevisionCache;
use AntiSpam\Shared\InMemoryCache;
use AntiSpam\Tests\Support\CountingReputationProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Exact numbers, exact strings, exact boundaries — no "assertTrue( $x > 0 )" where 1 is the answer.
 */
final class HardeningBoundariesTest extends TestCase {

	/**
	 * Defaults: 5 failures in 60 s open the breaker for 300 s — and the fourth failure must not.
	 *
	 * @return void
	 */
	public function test_breaker_default_thresholds_are_exact(): void {
		$breaker = new CircuitBreaker( new FrozenClock() );

		for ( $i = 0; $i < 4; $i++ ) {
			$breaker->recordFailure();
		}

		self::assertFalse( $breaker->isOpen(), 'four failures must not open a threshold-5 breaker' );
		self::assertSame( CircuitState::Closed, $breaker->state() );
		self::assertSame( 0, $breaker->retryAfterSeconds() );

		$breaker->recordFailure();

		self::assertTrue( $breaker->isOpen() );
		self::assertSame( 300, $breaker->retryAfterSeconds() );
	}

	/**
	 * `retryAfterSeconds()` counts down one second at a time and hits zero at the cooldown boundary.
	 *
	 * @return void
	 */
	public function test_breaker_counts_down_to_the_cooldown_boundary(): void {
		$clock   = new FrozenClock();
		$breaker = new CircuitBreaker( $clock, 1, 60, 120 );

		$breaker->recordFailure();
		$clock->advance( 1 );

		self::assertSame( 119, $breaker->retryAfterSeconds() );
		self::assertTrue( $breaker->isOpen() );

		$clock->advance( 118 );

		self::assertSame( 1, $breaker->retryAfterSeconds() );
		self::assertSame( CircuitState::Open, $breaker->state() );

		$clock->advance( 1 );

		self::assertSame( 0, $breaker->retryAfterSeconds() );
		self::assertSame( CircuitState::HalfOpen, $breaker->state() );
		self::assertFalse( $breaker->isOpen() );
	}

	/**
	 * The failure window is inclusive: a failure exactly `windowSeconds` old still counts, one more
	 * second older does not.
	 *
	 * @return void
	 */
	public function test_breaker_window_is_inclusive_and_expires(): void {
		$clock   = new FrozenClock();
		$breaker = new CircuitBreaker( $clock, 2, 60, 300 );

		$breaker->recordFailure();
		$clock->advance( 60 );
		$breaker->recordFailure();

		self::assertTrue( $breaker->isOpen(), 'a failure exactly at the window edge still counts' );

		$second = new CircuitBreaker( $clock, 2, 60, 300 );
		$second->recordFailure();
		$clock->advance( 61 );
		$second->recordFailure();

		self::assertFalse( $second->isOpen(), 'a failure older than the window is forgotten' );
	}

	/**
	 * Only one probe leaves the breaker while it is half-open, and a failure re-opens it.
	 *
	 * @return void
	 */
	public function test_breaker_allows_exactly_one_probe(): void {
		$clock   = new FrozenClock();
		$breaker = new CircuitBreaker( $clock, 1, 60, 10 );

		$breaker->recordFailure();
		$clock->advance( 10 );

		self::assertTrue( $breaker->allowsProbe() );
		self::assertFalse( $breaker->allowsProbe(), 'second probe while the first is in flight' );

		$breaker->recordFailure();

		self::assertTrue( $breaker->isOpen() );
		self::assertSame( 10, $breaker->retryAfterSeconds() );

		$clock->advance( 10 );

		self::assertTrue( $breaker->allowsProbe() );
		$breaker->recordSuccess();

		self::assertSame( CircuitState::Closed, $breaker->state() );
		self::assertSame( 0, $breaker->retryAfterSeconds() );
	}

	/**
	 * Non-positive parameters are rejected instead of producing a breaker that never opens.
	 *
	 * @return void
	 */
	public function test_breaker_rejects_non_positive_parameters(): void {
		foreach ( array( array( 0, 60, 300 ), array( 1, 0, 300 ), array( 1, 60, 0 ) ) as $case ) {
			try {
				new CircuitBreaker( new FrozenClock(), $case[0], $case[1], $case[2] );
				self::fail( 'expected InvalidArgumentException for ' . \implode( '/', $case ) );
			} catch ( InvalidArgumentException $exception ) {
				self::assertSame( 'Circuit breaker parameters must be positive.', $exception->getMessage() );
			}
		}
	}

	/**
	 * Keys are namespaced with the settings revision, and a settings write makes them unreachable.
	 *
	 * @return void
	 */
	public function test_revision_cache_namespaces_every_key(): void {
		$settings = new InMemorySettingsRepository();
		$inner    = new InMemoryCache( new FrozenClock() );
		$cache    = new RevisionCache( $inner, $settings );

		$cache->set( 'answer', 42 );

		self::assertSame( 42, $inner->get( 'r0:answer' ) );
		self::assertSame( 42, $cache->get( 'answer' ) );
		self::assertTrue( $cache->has( 'answer' ) );

		$settings->set( SettingKey::RetentionDays, SettingValue::fromInt( 30 ) );

		self::assertSame( 1, $settings->revision() );
		self::assertNull( $cache->get( 'answer' ), 'a settings write must invalidate the old namespace' );
		self::assertFalse( $cache->has( 'answer' ) );
		self::assertSame( 42, $inner->get( 'r0:answer' ), 'the old namespace is still there, just unreachable' );
	}

	/**
	 * Bulk operations go through the same namespace, and clear() empties the inner cache.
	 *
	 * @return void
	 */
	public function test_revision_cache_bulk_operations_are_namespaced(): void {
		$settings = new InMemorySettingsRepository();
		$inner    = new InMemoryCache( new FrozenClock() );
		$cache    = new RevisionCache( $inner, $settings );

		self::assertTrue(
			$cache->setMultiple(
				array(
					'a' => 1,
					'b' => 2,
				)
			)
		);
		self::assertSame( 1, $inner->get( 'r0:a' ) );
		self::assertSame( 2, $inner->get( 'r0:b' ) );

		self::assertSame(
			array(
				'a' => 1,
				'b' => 2,
			),
			$cache->getMultiple( array( 'a', 'b' ) )
		);
		self::assertSame( 'fallback', $cache->get( 'missing', 'fallback' ) );

		self::assertTrue( $cache->deleteMultiple( array( 'a' ) ) );
		self::assertFalse( $inner->has( 'r0:a' ) );
		self::assertTrue( $inner->has( 'r0:b' ) );

		self::assertTrue( $cache->delete( 'b' ) );
		self::assertFalse( $cache->has( 'b' ) );

		$cache->set( 'c', 3 );
		self::assertTrue( $cache->clear() );
		self::assertNull( $inner->get( 'r0:c' ) );
	}

	/**
	 * The decorator identity carries the TTL, so a policy change cannot read stale entries.
	 *
	 * @return void
	 */
	public function test_caching_provider_identity_includes_ttl(): void {
		$inner = new CountingReputationProvider( Result::ok( $this->record() ), 'upstream' );

		self::assertSame(
			'upstream:ttl30',
			( new CachingReputationProvider( $inner, new InMemoryCache( new FrozenClock() ), 30 ) )->hashCode()
		);
		self::assertSame(
			'upstream:ttl86400',
			( new CachingReputationProvider( $inner, new InMemoryCache( new FrozenClock() ) ) )->hashCode()
		);
	}

	/**
	 * A success is cached once and replayed; a failure is never cached.
	 *
	 * @return void
	 */
	public function test_caching_provider_caches_only_successes(): void {
		$cache  = new InMemoryCache( new FrozenClock() );
		$ok     = new CountingReputationProvider( Result::ok( $this->record() ), 'ok-provider' );
		$cached = new CachingReputationProvider( $ok, $cache, 60 );
		$ip     = IpAddress::fromString( '203.0.113.30' );

		self::assertTrue( $cached->lookup( $ip, EmailAddress::fromString( 'user@example.com' ) )->isOk() );
		self::assertTrue( $cached->lookup( $ip, EmailAddress::fromString( 'user@example.com' ) )->isOk() );
		self::assertSame( 1, $ok->calls, 'the second lookup must be served from the cache' );

		// A different email is a different subject: it must not reuse the cached record.
		self::assertTrue( $cached->lookup( $ip, EmailAddress::fromString( 'other@example.com' ) )->isOk() );
		self::assertSame( 2, $ok->calls );

		$failing  = new CountingReputationProvider( Result::err( new Failure( 'reputation.timeout' ) ), 'fail' );
		$degraded = new CachingReputationProvider( $failing, new InMemoryCache( new FrozenClock() ), 60 );

		self::assertTrue( $degraded->lookup( $ip )->isErr() );
		self::assertTrue( $degraded->lookup( $ip )->isErr() );
		self::assertSame( 2, $failing->calls, 'failures must never be cached' );
	}

	/**
	 * Email normalisation, limits and masking are exact.
	 *
	 * @return void
	 */
	public function test_email_boundaries_are_exact(): void {
		$email = EmailAddress::fromString( "  User.Name+tag@Example.COM \n" );

		self::assertSame( 'user.name+tag@example.com', $email->normalized() );
		self::assertSame( 'example.com', $email->domain() );
		self::assertSame( 'user.name+tag', $email->localPart() );
		self::assertSame( 'u***@example.com', $email->masked() );

		$local64 = \str_repeat( 'a', 64 ) . '@example.com';
		self::assertTrue( EmailAddress::isValid( $local64 ), 'a 64-character local part is still valid' );
		self::assertFalse( EmailAddress::isValid( \str_repeat( 'a', 65 ) . '@example.com' ) );

		// 254 characters is the documented maximum: one more is invalid.
		$domain = '@' . \str_repeat( 'b', 63 ) . '.' . \str_repeat( 'c', 63 ) . '.' . \str_repeat( 'd', 61 ) . '.com';
		$at254  = \str_repeat( 'a', 254 - \strlen( $domain ) ) . $domain;

		self::assertSame( 254, \strlen( $at254 ) );
		self::assertTrue( EmailAddress::isValid( $at254 ) );
		self::assertFalse( EmailAddress::isValid( 'a' . $at254 ) );

		foreach ( array( '', ' ', 'no-at-sign', 'a@', '@example.com', 'a@b', 'a b@example.com' ) as $invalid ) {
			self::assertFalse( EmailAddress::isValid( $invalid ), 'must be invalid: ' . $invalid );
		}
	}

	/**
	 * IP addresses: version detection, exact loopback match and the documented truncation.
	 *
	 * @return void
	 */
	public function test_ip_boundaries_are_exact(): void {
		self::assertSame( 4, IpAddress::fromString( '203.0.113.31' )->version() );
		self::assertSame( 6, IpAddress::fromString( '2001:db8::1' )->version() );
		self::assertSame( 4, IpAddress::fromString( '127.0.0.1' )->version() );

		self::assertTrue( IpAddress::fromString( '127.0.0.1' )->isLoopback() );
		self::assertTrue( IpAddress::fromString( '::1' )->isLoopback() );
		self::assertFalse( IpAddress::fromString( '127.0.0.2' )->isLoopback() );

		self::assertSame( '203.0.113.0', (string) IpAddress::fromString( '203.0.113.77' )->anonymized() );
		self::assertSame( '2001:db8::', (string) IpAddress::fromString( '2001:db8::1' )->anonymized() );
		self::assertSame( '::', (string) IpAddress::fromString( '::1' )->anonymized() );

		$hash = IpAddress::fromString( '203.0.113.77' )->hash( 'salt-a' );

		self::assertSame( 64, \strlen( $hash ) );
		self::assertSame( $hash, IpAddress::fromString( '203.0.113.77' )->hash( 'salt-a' ) );
		self::assertNotSame( $hash, IpAddress::fromString( '203.0.113.77' )->hash( 'salt-b' ) );

		self::assertTrue( IpAddress::fromString( '::1' )->equals( IpAddress::fromString( '::1' ) ) );
		self::assertFalse( IpAddress::fromString( '::1' )->equals( IpAddress::fromString( '::2' ) ) );
		self::assertFalse( IpAddress::isValid( '300.1.1.1' ) );
	}

	/**
	 * A reputation record for the tests above.
	 *
	 * @return ReputationRecord
	 */
	private function record(): ReputationRecord {
		return new ReputationRecord( false, 10, 'test', new DateTimeImmutable( '@1700000000' ) );
	}
}
