<?php
/**
 * Unit tests for the rate-limit value objects (docs/TESTING.md T2, T8.14).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;
use AntiSpam\Core\Domain\Subject;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Keys are derived from hashed subjects, so changing the UA or a header cannot reset a bucket.
 */
final class RateLimitTest extends TestCase {

	/**
	 * Keys built from a subject never contain the raw value.
	 *
	 * @return void
	 */
	public function test_key_hides_the_subject(): void {
		$ip  = IpAddress::fromString( '203.0.113.7' );
		$key = RateLimitKey::fromSubject( Subject::fromIp( $ip ), 'comment' );

		self::assertTrue( \str_contains( (string) $key, 'ip:' ) );
		self::assertTrue( \str_contains( (string) $key, ':comment' ) );
		self::assertFalse( \str_contains( (string) $key, '203.0.113.7' ) );
		self::assertSame( (string) $key, $key->value() );
	}

	/**
	 * Same subject and action produce the same key; different actions do not.
	 *
	 * @return void
	 */
	public function test_key_is_deterministic_per_action(): void {
		$subject = Subject::fromEmail( EmailAddress::fromString( 'user@example.com' ) );

		self::assertTrue( RateLimitKey::fromSubject( $subject, 'comment' )->equals( RateLimitKey::fromSubject( $subject, 'comment' ) ) );
		self::assertFalse( RateLimitKey::fromSubject( $subject, 'comment' )->equals( RateLimitKey::fromSubject( $subject, 'checkout' ) ) );
	}

	/**
	 * Invalid action names are rejected, as are unsafe raw keys.
	 *
	 * @return void
	 */
	public function test_key_validation(): void {
		$subject = Subject::fromIp( IpAddress::fromString( '198.51.100.9' ) );

		$actionThrew = false;

		try {
			RateLimitKey::fromSubject( $subject, 'NOT AN ACTION' );
		} catch ( InvalidArgumentException $exception ) {
			$actionThrew = true;
		}

		$rawThrew = false;

		try {
			RateLimitKey::fromString( 'has spaces' );
		} catch ( InvalidArgumentException $exception ) {
			$rawThrew = true;
		}

		self::assertTrue( $actionThrew );
		self::assertTrue( $rawThrew );
		self::assertSame( 'custom:key-1', RateLimitKey::fromString( 'custom:key-1' )->value() );
	}

	/**
	 * Policy refuses nonsense limits.
	 *
	 * @return void
	 */
	public function test_policy_validation(): void {
		$policy = RateLimitPolicy::default();

		self::assertSame( 5, $policy->limit() );
		self::assertSame( 600, $policy->windowSeconds() );

		$threw = false;

		try {
			new RateLimitPolicy( 0, 60 );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		$windowThrew = false;

		try {
			new RateLimitPolicy( 1, 0 );
		} catch ( InvalidArgumentException $exception ) {
			$windowThrew = true;
		}

		self::assertTrue( $threw );
		self::assertTrue( $windowThrew );
	}

	/**
	 * Results carry the retry hint only when denied.
	 *
	 * @return void
	 */
	public function test_result_factories(): void {
		$allowed = RateLimitResult::allowed( 4 );
		$denied  = RateLimitResult::denied( 120 );

		self::assertTrue( $allowed->isAllowed() );
		self::assertSame( 4, $allowed->remaining() );
		self::assertSame( 0, $allowed->retryAfterSeconds() );

		self::assertFalse( $denied->isAllowed() );
		self::assertSame( 0, $denied->remaining() );
		self::assertSame( 120, $denied->retryAfterSeconds() );
	}

	/**
	 * Negative counters are rejected.
	 *
	 * @return void
	 */
	public function test_result_validation(): void {
		$threw = false;

		try {
			RateLimitResult::allowed( -1 );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}
}
