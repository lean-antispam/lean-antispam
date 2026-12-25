<?php
/**
 * Unit tests for the PSR-16 in-memory cache (docs/TESTING.md T2, T9.6).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Shared\InMemoryCache;
use AntiSpam\Tests\Support\FrozenClock;
use DateInterval;
use PHPUnit\Framework\TestCase;

/**
 * Expiry is clock-driven, so TTL behaviour is asserted without sleeping.
 */
final class InMemoryCacheTest extends TestCase {

	/**
	 * Basic get/set/has/delete cycle.
	 *
	 * @return void
	 */
	public function test_set_get_has_delete(): void {
		$cache = new InMemoryCache( new FrozenClock() );

		self::assertFalse( $cache->has( 'missing' ) );
		self::assertSame( 'fallback', $cache->get( 'missing', 'fallback' ) );
		self::assertTrue( $cache->set( 'key', 'value' ) );
		self::assertSame( 'value', $cache->get( 'key' ) );
		self::assertTrue( $cache->has( 'key' ) );
		self::assertTrue( $cache->delete( 'key' ) );
		self::assertFalse( $cache->has( 'key' ) );
	}

	/**
	 * Integer TTL expires against the injected clock.
	 *
	 * @return void
	 */
	public function test_integer_ttl_expires(): void {
		$clock = new FrozenClock();
		$cache = new InMemoryCache( $clock );

		$cache->set( 'key', 'value', 60 );

		$clock->advance( 59 );
		self::assertSame( 'value', $cache->get( 'key' ) );

		$clock->advance( 2 );
		self::assertNull( $cache->get( 'key' ) );
		self::assertFalse( $cache->has( 'key' ) );
	}

	/**
	 * DateInterval TTL is supported as PSR-16 requires.
	 *
	 * @return void
	 */
	public function test_interval_ttl_expires(): void {
		$clock = new FrozenClock();
		$cache = new InMemoryCache( $clock );

		$cache->set( 'key', 'value', new DateInterval( 'PT10M' ) );
		self::assertSame( 'value', $cache->get( 'key' ) );

		$clock->advance( 601 );
		self::assertNull( $cache->get( 'key' ) );
	}

	/**
	 * A zero or negative TTL expires immediately.
	 *
	 * @return void
	 */
	public function test_zero_ttl_expires_immediately(): void {
		$cache = new InMemoryCache( new FrozenClock() );

		$cache->set( 'key', 'value', 0 );

		self::assertNull( $cache->get( 'key' ) );
	}

	/**
	 * Multi-value helpers and clearing.
	 *
	 * @return void
	 */
	public function test_multiple_and_clear(): void {
		$cache = new InMemoryCache( new FrozenClock() );

		$cache->setMultiple(
			array(
				'a' => 1,
				'b' => 2,
			)
		);

		self::assertSame(
			array(
				'a' => 1,
				'b' => 2,
			),
			$cache->getMultiple( array( 'a', 'b' ) )
		);
		self::assertSame(
			array(
				'a' => 1,
				'z' => 'none',
			),
			$cache->getMultiple( array( 'a', 'z' ), 'none' )
		);
		self::assertTrue( $cache->deleteMultiple( array( 'a', 'b' ) ) );
		self::assertNull( $cache->get( 'a' ) );

		$cache->set( 'c', 3 );
		self::assertTrue( $cache->clear() );
		self::assertNull( $cache->get( 'c' ) );
	}

	/**
	 * Non-string keys are ignored instead of crashing on hostile input.
	 *
	 * @return void
	 */
	public function test_non_string_keys_are_skipped(): void {
		$cache = new InMemoryCache( new FrozenClock() );

		self::assertTrue(
			$cache->setMultiple(
				array(
					1    => 'one',
					'ok' => 'yes',
				)
			)
		);
		self::assertNull( $cache->get( '1' ) );
		self::assertSame( 'yes', $cache->get( 'ok' ) );
		self::assertTrue( $cache->deleteMultiple( array( 2, 'ok' ) ) );
		self::assertNull( $cache->get( 'ok' ) );
	}
}
