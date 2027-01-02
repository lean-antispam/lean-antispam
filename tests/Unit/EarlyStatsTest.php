<?php
/**
 * Unit tests for the report's counters (P7.5 C2, ADR-109).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Platform\WordPress\Adapter\WpEarlyStats;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The numbers a site owner reads, and the cost of producing them: one option, a ring of days, at most
 * one write a minute, and a flag that says whether the number is exact or a sample.
 */
final class EarlyStatsTest extends WordPressTestCase {

	/**
	 * Every test starts from an empty counter.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		WpEarlyStats::reset();

		Functions\when( 'wp_using_ext_object_cache' )->justReturn( false );
	}

	/**
	 * Refusals are counted per bucket and per claimed crawler.
	 *
	 * @return void
	 */
	public function test_refusals_are_counted_by_bucket_and_crawler(): void {
		$stats = $this->stats();

		$stats->record( 'list' );
		$stats->record( 'list', 'gptbot' );
		$stats->record( 'flood' );
		$stats->record( 'would' );

		$summary = $stats->summary( 30 );

		self::assertSame( 2, $summary['list'] );
		self::assertSame( 1, $summary['flood'] );
		self::assertSame( 1, $summary['would'] );
		self::assertSame( array( 'gptbot' => 1 ), $summary['bots'] );
		self::assertSame( 3 * WpEarlyStats::ESTIMATED_PAGE_BYTES, $summary['bytes'], 'only real refusals save bytes' );
	}

	/**
	 * Without an object cache the numbers are a sample, and the summary says so.
	 *
	 * @return void
	 */
	public function test_without_an_object_cache_the_numbers_are_marked_as_sampled(): void {
		$summary = $this->stats()->summary( 30 );

		self::assertTrue( $summary['sampled'] );
	}

	/**
	 * With an object cache the counters are cache operations, and the summary reports exactness.
	 *
	 * @return void
	 */
	public function test_with_an_object_cache_the_numbers_are_exact(): void {
		$stats = new class( $this->settings( 30 ), new FrozenClock( '2026-12-11T12:00:00+00:00' ) ) extends WpEarlyStats {
			/**
			 * In-memory stand-in for the object cache.
			 *
			 * @var array<string,int>
			 */
			public array $cache = array();

			/**
			 * Locks handed out, per key.
			 *
			 * @var array<string,bool>
			 */
			public array $locks = array();

			/**
			 * Pretend a persistent cache is installed.
			 *
			 * @return bool
			 */
			protected function hasPersistentCache(): bool {
				return true;
			}

			/**
			 * First writer wins.
			 *
			 * @param string $key Counter key.
			 * @param int    $value Initial value.
			 * @param int    $ttl Lifetime.
			 * @return bool
			 */
			protected function cacheAdd( string $key, int $value, int $ttl ): bool {
				unset( $ttl );

				if ( \str_starts_with( $key, 'antispam_early_flush_' ) ) {
					if ( isset( $this->locks[ $key ] ) ) {
						return false;
					}

					$this->locks[ $key ] = true;

					return true;
				}

				if ( \array_key_exists( $key, $this->cache ) ) {
					return false;
				}

				$this->cache[ $key ] = $value;

				return true;
			}

			/**
			 * Reads a counter.
			 *
			 * @param string $key Counter key.
			 * @return int
			 */
			protected function cacheGet( string $key ): int {
				return $this->cache[ $key ] ?? 0;
			}

			/**
			 * Adds to a counter.
			 *
			 * @param string $key Counter key.
			 * @param int    $count Amount.
			 * @return void
			 */
			protected function cacheIncrement( string $key, int $count ): void {
				$this->cache[ $key ] = ( $this->cache[ $key ] ?? 0 ) + $count;
			}

			/**
			 * Cuts a counter by what the ring took.
			 *
			 * @param string $key Counter key.
			 * @param int    $count Amount.
			 * @return void
			 */
			protected function cacheCut( string $key, int $count ): void {
				$this->cache[ $key ] = ( $this->cache[ $key ] ?? 0 ) - $count;
			}
		};

		$stats->record( 'flood' );
		$stats->record( 'flood' );

		$summary = $stats->summary( 30 );

		self::assertFalse( $summary['sampled'], 'an object cache makes the numbers exact' );
		self::assertSame( 2, $summary['flood'] );
	}

	/**
	 * The ring is trimmed to the retention window, so its size never depends on traffic.
	 *
	 * @return void
	 */
	public function test_the_ring_is_trimmed_to_the_retention_window(): void {
		$settings = $this->settings( 5 );
		$clock    = new FrozenClock( '2026-12-11T12:00:00+00:00' );
		$stats    = new WpEarlyStats( $settings, $clock );

		$ring = array();

		for ( $day = 1; $day <= 12; $day++ ) {
			$ring[ '2026-12-' . \str_pad( (string) $day, 2, '0', \STR_PAD_LEFT ) ] = array(
				'list'   => 1,
				'flood'  => 0,
				'tuning' => 0,
				'would'  => 0,
				'bots'   => array(),
			);
		}

		$this->options()->set( WpEarlyStats::OPTION, $ring );

		$stats->record( 'list' );

		$stored = $this->options()->get( WpEarlyStats::OPTION );

		self::assertIsArray( $stored );
		self::assertLessThanOrEqual( 5, \count( $stored ), 'the ring respects the retention window' );
	}

	/**
	 * Two records in the same minute produce one write: the lock is the debounce.
	 *
	 * @return void
	 */
	public function test_a_single_minute_writes_once(): void {
		$stats = $this->stats();

		$stats->record( 'list' );
		$stats->record( 'list' );

		$stored = $this->options()->get( WpEarlyStats::OPTION );

		self::assertIsArray( $stored );

		$day = \array_values( $stored )[0];

		// Both refusals are in the same request, so both are counted — the lock only stops a *second*
		// writer from repeating the fold within the same minute.
		self::assertSame( 2, $day['list'] );
	}

	/**
	 * The summary window is clamped, and a summary of nothing is zeros rather than an error.
	 *
	 * @return void
	 */
	public function test_an_empty_report_is_zeros(): void {
		$summary = $this->stats()->summary( 9999 );

		self::assertSame( 0, $summary['list'] );
		self::assertSame( 0, $summary['bytes'] );
		self::assertSame( array(), $summary['bots'] );
	}

	/**
	 * Builds the store over the shared option store.
	 *
	 * @param int $retentionDays Retention window.
	 * @return WpEarlyStats
	 */
	private function stats( int $retentionDays = 30 ): WpEarlyStats {
		return new WpEarlyStats( $this->settings( $retentionDays ), new FrozenClock( '2026-12-11T12:00:00+00:00' ) );
	}

	/**
	 * Settings with a retention window.
	 *
	 * @param int $days Days.
	 * @return \AntiSpam\Tests\Support\InMemorySettingsRepository
	 */
	private function settings( int $days ): \AntiSpam\Tests\Support\InMemorySettingsRepository {
		$settings = new \AntiSpam\Tests\Support\InMemorySettingsRepository();
		$settings->set( SettingKey::RetentionDays, SettingValue::fromInt( $days ) );

		return $settings;
	}
}
