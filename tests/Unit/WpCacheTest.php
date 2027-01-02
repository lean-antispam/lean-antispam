<?php
/**
 * PSR-16 adapter over transients (ADR-270).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\ReputationRecord;
use AntiSpam\Platform\WordPress\Adapter\WpCache;
use AntiSpam\Tests\Support\WordPressTestCase;
use DateInterval;
use DateTimeImmutable;

/**
 * The keys are hashed, a miss returns the caller's default, and a stored object comes back as it
 * went in — that is everything a cached reputation verdict relies on.
 */
final class WpCacheTest extends WordPressTestCase {

	/**
	 * A stored value is read back under the same key.
	 *
	 * @return void
	 */
	public function test_stored_value_is_read_back(): void {
		$cache = new WpCache();
		$cache->set( 'rep:abc', 'verdict', 60 );

		self::assertSame( 'verdict', $cache->get( 'rep:abc' ) );
		self::assertTrue( $cache->has( 'rep:abc' ) );
	}

	/**
	 * A miss answers with the default, never with `false` (PSR-16 §1.2).
	 *
	 * @return void
	 */
	public function test_miss_returns_the_default(): void {
		$cache = new WpCache();

		self::assertNull( $cache->get( 'missing' ) );
		self::assertSame( 'fallback', $cache->get( 'missing', 'fallback' ) );
		self::assertFalse( $cache->has( 'missing' ) );
	}

	/**
	 * Objects survive the round trip: the cached value is a value object, not a scalar.
	 *
	 * @return void
	 */
	public function test_a_value_object_round_trips(): void {
		$record = new ReputationRecord( true, 80, 'stub', new DateTimeImmutable( '2026-01-01T00:00:00+00:00' ) );
		$cache  = new WpCache();
		$cache->set( 'rep:object', $record, 3600 );

		self::assertSame( $record, $cache->get( 'rep:object' ) );
	}

	/**
	 * Delete removes the value.
	 *
	 * @return void
	 */
	public function test_delete_removes_the_value(): void {
		$cache = new WpCache();
		$cache->set( 'rep:gone', 1, 60 );
		$cache->delete( 'rep:gone' );

		self::assertNull( $cache->get( 'rep:gone' ) );
	}

	/**
	 * The stored option name is a hash with our prefix: a caller's key never becomes an option name
	 * (WordPress caps them at 172 characters and a raw key could collide with another plugin).
	 *
	 * @return void
	 */
	public function test_the_option_name_is_a_prefixed_hash(): void {
		$key   = \str_repeat( 'x', 300 );
		$cache = new WpCache();
		$cache->set( $key, 'value', 60 );

		self::assertSame( 'value', $cache->get( $key ) );
		self::assertNull( $cache->get( \substr( $key, 0, 200 ) ), 'a different key is a different entry' );
	}

	/**
	 * A TTL may also be a DateInterval, and a null TTL still expires (no permanent cache entry).
	 *
	 * @return void
	 */
	public function test_ttl_forms_are_accepted(): void {
		$cache = new WpCache();

		self::assertTrue( $cache->set( 'rep:interval', 1, new DateInterval( 'PT1H' ) ) );
		self::assertTrue( $cache->set( 'rep:null', 2 ) );
		self::assertSame( 2, $cache->get( 'rep:null' ) );
	}

	/**
	 * The bulk helpers are the per-key loop, and clear() never wipes the whole site's transients.
	 *
	 * @return void
	 */
	public function test_bulk_helpers_and_no_clear(): void {
		$cache = new WpCache();
		$cache->setMultiple(
			array(
				'rep:a' => 1,
				'rep:b' => 2,
			),
			60
		);

		self::assertSame(
			array(
				'rep:a' => 1,
				'rep:b' => 2,
			),
			$cache->getMultiple( array( 'rep:a', 'rep:b' ) )
		);
		self::assertTrue( $cache->deleteMultiple( array( 'rep:a', 'rep:b' ) ) );
		self::assertFalse( $cache->clear(), 'a plugin may not drop every transient of the site' );
	}
}
