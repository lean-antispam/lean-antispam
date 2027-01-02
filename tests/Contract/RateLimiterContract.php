<?php
/**
 * Contract every RateLimiter implementation must satisfy (docs/TESTING.md T5, T9.11).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * A limiter that lets a flood through, or that leaks buckets between subjects, breaks T8.14.
 */
abstract class RateLimiterContract extends WordPressTestCase {

	/**
	 * Clock shared by the limiter and the test.
	 *
	 * @var FrozenClock|null
	 */
	private ?FrozenClock $frozenClock = null;

	/**
	 * Resets the clock before every test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->frozenClock = new FrozenClock();
	}

	/**
	 * Clock shared by the limiter and the test.
	 *
	 * @return FrozenClock
	 */
	protected function clock(): FrozenClock {
		return $this->frozenClock ??= new FrozenClock();
	}

	/**
	 * Builds a fresh limiter over the shared clock.
	 *
	 * @return RateLimiterInterface
	 */
	abstract protected function limiter(): RateLimiterInterface;

	/**
	 * Allows exactly `limit` events, then denies with a retry hint.
	 *
	 * @return void
	 */
	public function test_allows_limit_then_denies(): void {
		$limiter = $this->limiter();
		$key     = $this->key( '203.0.113.7' );
		$policy  = new RateLimitPolicy( 2, 60 );

		self::assertTrue( $limiter->consume( $key, $policy )->isAllowed() );
		self::assertTrue( $limiter->consume( $key, $policy )->isAllowed() );

		$denied = $limiter->consume( $key, $policy );

		self::assertFalse( $denied->isAllowed() );
		self::assertSame( 0, $denied->remaining() );
		self::assertGreaterThan( 0, $denied->retryAfterSeconds() );
	}

	/**
	 * The window resets after the configured time.
	 *
	 * @return void
	 */
	public function test_window_resets(): void {
		$limiter = $this->limiter();
		$key     = $this->key( '203.0.113.8' );
		$policy  = new RateLimitPolicy( 1, 60 );

		self::assertTrue( $limiter->consume( $key, $policy )->isAllowed() );
		self::assertFalse( $limiter->consume( $key, $policy )->isAllowed() );

		$this->clock()->advance( 61 );

		self::assertTrue( $limiter->consume( $key, $policy )->isAllowed() );
	}

	/**
	 * Buckets do not leak between subjects.
	 *
	 * @return void
	 */
	public function test_buckets_are_isolated(): void {
		$limiter = $this->limiter();
		$policy  = new RateLimitPolicy( 1, 60 );

		self::assertTrue( $limiter->consume( $this->key( '203.0.113.9' ), $policy )->isAllowed() );
		self::assertFalse( $limiter->consume( $this->key( '203.0.113.9' ), $policy )->isAllowed() );
		self::assertTrue( $limiter->consume( $this->key( '203.0.113.10' ), $policy )->isAllowed() );
	}

	/**
	 * Remaining count is reported, so callers can back off before being denied.
	 *
	 * @return void
	 */
	public function test_remaining_is_reported(): void {
		$limiter = $this->limiter();
		$key     = $this->key( '203.0.113.11' );
		$policy  = new RateLimitPolicy( 3, 60 );

		self::assertSame( 2, $limiter->consume( $key, $policy )->remaining() );
		self::assertSame( 1, $limiter->consume( $key, $policy )->remaining() );
		self::assertSame( 0, $limiter->consume( $key, $policy )->remaining() );
	}

	/**
	 * Builds a bucket key for an address.
	 *
	 * @param string $ip Client address.
	 * @return RateLimitKey
	 */
	protected function key( string $ip ): RateLimitKey {
		return RateLimitKey::fromSubject( Subject::fromIp( IpAddress::fromString( $ip ) ), 'comment' );
	}
}
