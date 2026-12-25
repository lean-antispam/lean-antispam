<?php
/**
 * Unit tests for the Shared infrastructure and Null Object implementations (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Support\NullEventDispatcher;
use AntiSpam\Core\Support\NullReputationProvider;
use AntiSpam\Core\Support\NullTranslator;
use AntiSpam\Shared\SecureRandom;
use AntiSpam\Shared\SystemClock;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Degraded wiring must be explicit and side-effect free.
 */
final class SharedInfraTest extends TestCase {

	/**
	 * The system clock returns a UTC instant.
	 *
	 * @return void
	 */
	public function test_system_clock_returns_utc_now(): void {
		$now = ( new SystemClock() )->now();

		self::assertInstanceOf( DateTimeImmutable::class, $now );
		self::assertSame( 'UTC', $now->getTimezone()->getName() );
	}

	/**
	 * The CSPRNG port returns the requested number of bytes.
	 *
	 * @return void
	 */
	public function test_secure_random_returns_requested_length(): void {
		$random = new SecureRandom();

		self::assertSame( 16, \strlen( $random->bytes( 16 ) ) );
		self::assertTrue( $random->bytes( 16 ) !== $random->bytes( 16 ) );
	}

	/**
	 * A non-positive length is a programming error.
	 *
	 * @return void
	 */
	public function test_secure_random_rejects_zero_length(): void {
		$threw = false;

		try {
			( new SecureRandom() )->bytes( 0 );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * The null translator returns keys, never partially formatted strings.
	 *
	 * @return void
	 */
	public function test_null_translator_returns_key(): void {
		self::assertSame( 'decision.blocked', ( new NullTranslator() )->t( 'decision.blocked', array( '%count%' => 3 ) ) );
	}

	/**
	 * The null event dispatcher accepts any PII-free payload and does nothing.
	 *
	 * @return void
	 */
	public function test_null_event_dispatcher_is_a_noop(): void {
		( new NullEventDispatcher() )->dispatch(
			'decision.made',
			array(
				'action' => 'block',
				'score'  => 80,
			)
		);

		self::assertTrue( true );
	}

	/**
	 * The null reputation provider reports that enrichment is disabled.
	 *
	 * @return void
	 */
	public function test_null_reputation_provider_reports_disabled(): void {
		$provider = new NullReputationProvider();
		$result   = $provider->lookup( IpAddress::fromString( '203.0.113.7' ), EmailAddress::fromString( 'user@example.com' ) );

		self::assertSame( 'null', $provider->hashCode() );
		self::assertTrue( $result->isErr() );
		self::assertSame( 'reputation.disabled', $result->failure()?->code() );
	}
}
