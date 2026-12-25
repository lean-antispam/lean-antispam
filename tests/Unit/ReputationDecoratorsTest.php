<?php
/**
 * Unit tests for the reputation decorators (docs/TESTING.md T2, ADR-004).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\ReputationRecord;
use AntiSpam\Core\Support\CachingReputationProvider;
use AntiSpam\Core\Support\ChainedReputationProvider;
use AntiSpam\Core\Support\Result;
use AntiSpam\Shared\InMemoryCache;
use AntiSpam\Tests\Support\CountingReputationProvider;
use AntiSpam\Tests\Support\FrozenClock;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Caching must not cache failures, and the chain must stop at the first answer.
 */
final class ReputationDecoratorsTest extends TestCase {

	/**
	 * Successful lookups are cached; failures are retried.
	 *
	 * @return void
	 */
	public function test_cache_decorator(): void {
		$clock  = new FrozenClock();
		$record = new ReputationRecord( true, 90, 'fake', new DateTimeImmutable() );

		$okInner = new CountingReputationProvider( Result::ok( $record ) );
		$cached  = new CachingReputationProvider( $okInner, new InMemoryCache( $clock ), 60 );
		$ip      = IpAddress::fromString( '203.0.113.7' );
		$email   = EmailAddress::fromString( 'user@example.com' );

		self::assertTrue( $cached->lookup( $ip, $email )->isOk() );
		self::assertTrue( $cached->lookup( $ip, $email )->isOk() );
		self::assertSame( 1, $okInner->calls, 'Second lookup must be served from the cache.' );
		self::assertStringContainsString( 'counting', $cached->hashCode() );
		self::assertStringContainsString( 'ttl60', $cached->hashCode() );

		$clock->advance( 61 );

		self::assertTrue( $cached->lookup( $ip, $email )->isOk() );
		self::assertSame( 2, $okInner->calls, 'Expired entries must be refetched.' );

		$failInner = new CountingReputationProvider( Result::err( new Failure( 'reputation.timeout' ) ) );
		$failing   = new CachingReputationProvider( $failInner, new InMemoryCache( $clock ), 60 );

		self::assertTrue( $failing->lookup( $ip )->isErr() );
		self::assertTrue( $failing->lookup( $ip )->isErr() );
		self::assertSame( 2, $failInner->calls, 'Failures must never be cached.' );
	}

	/**
	 * The chain returns the first success and collapses total failure.
	 *
	 * @return void
	 */
	public function test_chain_decorator(): void {
		$ip     = IpAddress::fromString( '198.51.100.24' );
		$first  = new CountingReputationProvider( Result::err( new Failure( 'reputation.disabled' ) ), 'first' );
		$second = new CountingReputationProvider( Result::ok( new ReputationRecord( false, 10, 'second', new DateTimeImmutable() ) ), 'second' );
		$chain  = new ChainedReputationProvider( array( $first, $second ) );

		$result = $chain->lookup( $ip );

		self::assertTrue( $result->isOk() );
		self::assertSame( 'second', $result->unwrap()->provider() );
		self::assertSame( 1, $first->calls );
		self::assertSame( 1, $second->calls );
		self::assertStringContainsString( 'chain:first+second', $chain->hashCode() );

		$dead = new ChainedReputationProvider(
			array(
				new CountingReputationProvider( Result::err( new Failure( 'reputation.timeout' ) ) ),
				new CountingReputationProvider( Result::err( new Failure( 'reputation.disabled' ) ) ),
			)
		);

		self::assertSame( 'reputation.disabled', $dead->lookup( $ip )->failure()?->code() );

		$empty = new ChainedReputationProvider( array() );

		self::assertSame( 'reputation.no_provider', $empty->lookup( $ip )->failure()?->code() );
	}
}
