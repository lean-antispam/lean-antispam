<?php
/**
 * T9.11: a thousand simultaneous submissions from one address must not widen the limit.
 *
 * @package AntiSpam\Tests\Chaos
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Chaos;

use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * Every request gets its own object and its own PHP process in production; the only thing they
 * share is the database. So the limiter is rebuilt per call here too, and the fake database is the
 * only state.
 */
final class RateLimitBurstTest extends WordPressTestCase {

	/**
	 * Fake database in the global slot the adapters read.
	 *
	 * @var FakeWpdb|null
	 */
	private ?FakeWpdb $database = null;

	/**
	 * Clock shared by every limiter in a test.
	 *
	 * @var FrozenClock|null
	 */
	private ?FrozenClock $clock = null;

	/**
	 * Fresh database and clock per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->database = new FakeWpdb();
		$this->clock    = new FrozenClock();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = $this->database;
	}

	/**
	 * A thousand requests from one address get exactly `limit` through.
	 *
	 * The old transient implementation could not pass this: a request that lost the option mutex
	 * was counted as consumed without touching the bucket, so a burst walked past the limit.
	 *
	 * @return void
	 */
	public function test_thousand_requests_from_one_address(): void {
		$key     = $this->key( '203.0.113.20' );
		$policy  = new RateLimitPolicy( 5, 600 );
		$allowed = 0;
		$denied  = 0;
		$left    = array();

		for ( $request = 0; $request < 1_000; $request++ ) {
			// A fresh instance per request: state cannot hide in the object.
			$result = ( new WpRateLimiter( $this->clock() ) )->consume( $key, $policy );

			if ( $result->isAllowed() ) {
				++$allowed;
				$left[] = $result->remaining();

				continue;
			}

			++$denied;
			self::assertGreaterThan( 0, $result->retryAfterSeconds() );
		}

		self::assertSame( 5, $allowed );
		self::assertSame( 995, $denied );
		self::assertSame( array( 4, 3, 2, 1, 0 ), $left );
	}

	/**
	 * The race itself: a second request increments the same bucket while the first is mid-flight.
	 *
	 * A read-then-write limiter hands both the same "1 left" and lets both through; the atomic
	 * counter gives them 1 and 2, which is what `limit = 1` has to see.
	 *
	 * @return void
	 */
	public function test_interleaved_requests_cannot_both_pass(): void {
		$key     = $this->key( '203.0.113.21' );
		$policy  = new RateLimitPolicy( 1, 600 );
		$first   = new WpRateLimiter( $this->clock() );
		$second  = new WpRateLimiter( $this->clock() );
		$through = 0;
		$slipped = false;

		$database = $this->database();

		if ( null !== $database ) {
			$database->interleave = static function () use ( $second, $key, $policy, &$through, &$slipped ): void {
				$slipped = true;

				if ( $second->consume( $key, $policy )->isAllowed() ) {
					++$through;
				}
			};
		}

		if ( $first->consume( $key, $policy )->isAllowed() ) {
			++$through;
		}

		// Without this the test would pass silently whenever the limiter never touched the counter.
		self::assertTrue( $slipped, 'The second request never ran inside the first one.' );
		self::assertSame( 1, $through );
	}

	/**
	 * Windows roll over without a reset step, and the expired counter is swept.
	 *
	 * @return void
	 */
	public function test_window_rollover_starts_a_new_counter_and_drops_the_old_one(): void {
		$key    = $this->key( '203.0.113.22' );
		$policy = new RateLimitPolicy( 1, 60 );
		$clock  = $this->clock();

		self::assertTrue( ( new WpRateLimiter( $clock ) )->consume( $key, $policy )->isAllowed() );
		self::assertFalse( ( new WpRateLimiter( $clock ) )->consume( $key, $policy )->isAllowed() );
		self::assertCount( 1, $this->rows() );

		$clock->advance( 61 );

		self::assertTrue( ( new WpRateLimiter( $clock ) )->consume( $key, $policy )->isAllowed() );
		// The previous window's row is gone, so a subject leaves one hash behind, not a history.
		self::assertCount( 1, $this->rows() );
	}

	/**
	 * A database that refuses writes (read-only replica, missing table) throttles nothing.
	 *
	 * @return void
	 */
	public function test_storage_failure_fails_open(): void {
		unset( $GLOBALS['wpdb'] );

		$result = ( new WpRateLimiter( $this->clock() ) )->consume( $this->key( '203.0.113.23' ), new RateLimitPolicy( 1, 60 ) );

		self::assertTrue( $result->isAllowed() );
	}

	/**
	 * Buckets are isolated per subject even inside one window.
	 *
	 * @return void
	 */
	public function test_buckets_do_not_bleed_between_addresses(): void {
		$policy = new RateLimitPolicy( 1, 60 );

		self::assertTrue( ( new WpRateLimiter( $this->clock() ) )->consume( $this->key( '203.0.113.24' ), $policy )->isAllowed() );
		self::assertTrue( ( new WpRateLimiter( $this->clock() ) )->consume( $this->key( '203.0.113.25' ), $policy )->isAllowed() );
		self::assertCount( 2, $this->rows() );
	}

	/**
	 * Purge sweeps every counter row (uninstall, retention).
	 *
	 * @return void
	 */
	public function test_purge_removes_counters(): void {
		$policy = new RateLimitPolicy( 5, 600 );

		( new WpRateLimiter( $this->clock() ) )->consume( $this->key( '203.0.113.26' ), $policy );
		( new WpRateLimiter( $this->clock() ) )->consume( $this->key( '203.0.113.27' ), $policy );

		self::assertSame( 2, WpRateLimiter::purge() );
		self::assertSame( array(), $this->rows() );
	}

	/**
	 * Counter rows in the fake database.
	 *
	 * @return array<string,int>
	 */
	private function rows(): array {
		return $this->database()?->optionRows ?? array();
	}

	/**
	 * Fake database.
	 *
	 * @return FakeWpdb|null
	 */
	private function database(): ?FakeWpdb {
		return $this->database;
	}

	/**
	 * The increment has to happen inside the database, not between a read and a write in PHP.
	 *
	 * Pinned as a statement shape because this is the property that makes the race impossible: an
	 * UPDATE that increments and hands the post-increment value back through the session, and an
	 * INSERT IGNORE only when the window has no row yet. A read-modify-write implementation fails
	 * here, which is the regression this test exists to catch.
	 *
	 * The insert is deliberately not an upsert: on the INSERT branch MySQL puts the new `option_id`
	 * into `LAST_INSERT_ID()`, so reading it back would return a row id instead of the counter
	 * (ADR-056). A fresh window therefore returns 1 without a read.
	 *
	 * @return void
	 */
	public function test_counter_moves_inside_the_database(): void {
		( new WpRateLimiter( $this->clock() ) )->consume( $this->key( '203.0.113.28' ), new RateLimitPolicy( 5, 600 ) );

		$statements = $this->database()?->queries ?? array();

		self::assertGreaterThanOrEqual( 2, \count( $statements ) );
		self::assertStringContainsString( 'LAST_INSERT_ID(option_value + 1)', $statements[0] );
		self::assertStringContainsString( 'INSERT IGNORE INTO', $statements[1] );

		// Nothing anywhere reads the counter row: there is no value for a race to go stale.
		foreach ( $statements as $statement ) {
			self::assertDoesNotMatchRegularExpression( '/SELECT\s+option_value/i', $statement );
		}

		// A window that already has a row costs the increment and the read, nothing else.
		$before = \count( $statements );

		( new WpRateLimiter( $this->clock() ) )->consume( $this->key( '203.0.113.28' ), new RateLimitPolicy( 5, 600 ) );

		$warm = \array_slice( $this->database()?->queries ?? array(), $before );

		self::assertCount( 2, $warm, 'the warm path issues exactly an increment and a read' );
		self::assertStringContainsString( 'LAST_INSERT_ID(option_value + 1)', $warm[0] );
		self::assertStringContainsString( 'SELECT LAST_INSERT_ID()', $warm[1] );
	}

	/**
	 * Clock shared by every limiter in a test.
	 *
	 * @return FrozenClock
	 */
	private function clock(): FrozenClock {
		return $this->clock ??= new FrozenClock();
	}

	/**
	 * Bucket key for an address.
	 *
	 * @param string $ip Client address.
	 * @return RateLimitKey
	 */
	private function key( string $ip ): RateLimitKey {
		return RateLimitKey::fromSubject( Subject::fromIp( IpAddress::fromString( $ip ) ), 'comment' );
	}
}
