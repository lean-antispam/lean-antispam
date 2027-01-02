<?php
/**
 * Daily counts of early-layer refusals: one small ring buffer, written at most once a minute (ADR-109).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- the options table name comes from $wpdb and every value is bound via $wpdb->prepare().

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Support\GoodBots;
use AntiSpam\Platform\WordPress\Cli\EarlyStatsInterface;
use Psr\Clock\ClockInterface;

/**
 * The design in one paragraph: counts live in a 30-day ring inside **one** option with `autoload=no`
 * (≈5 KB, not in `alloptions`), so a page view pays nothing and the size never depends on traffic.
 * `record()` is called from the hot path, so it only touches memory: with a persistent object cache the
 * counters are atomic cache operations (exact numbers, no option write at all); without one they are
 * accumulated and folded into the ring at most **once a minute** via an atomic lock, which makes the
 * numbers a sample — and `summary()` says so instead of pretending otherwise.
 *
 * What is deliberately absent: addresses, domains, user agents and per-day per-IP rows. The report is a
 * count, and a count cannot be used to follow a visitor.
 *
 * Not `final`, and marked so: the two counting modes (exact on a persistent object cache, sampled
 * without one) differ only in four protected cache calls, and a test that proves the difference must not
 * need a WordPress install or a cache server.
 *
 * @extensible
 */
class WpEarlyStats implements EarlyStatsInterface {

	/**
	 * Option holding the ring.
	 */
	public const OPTION = 'antispam_early_daily';

	/**
	 * Object-cache group for counters and the flush lock.
	 */
	public const CACHE_GROUP = 'antispam_early';

	/**
	 * Option prefix of the per-minute flush lock (deleted by `HOOK_PURGE`).
	 */
	public const LOCK_PREFIX = 'antispam_early_flush_';

	/**
	 * Days kept in the ring, whatever the retention setting says.
	 */
	public const DAYS = 30;

	/**
	 * Documented estimate used for "bytes that never reached the page", in bytes.
	 */
	public const ESTIMATED_PAGE_BYTES = 51200;

	/**
	 * Counters a day carries.
	 *
	 * @var list<string>
	 */
	private const BUCKETS = array( 'list', 'flood', 'tuning', 'would' );

	/**
	 * Whether this instance already holds the fold lock.
	 *
	 * @var bool
	 */
	private bool $holding = false;

	/**
	 * Refusals seen in this request, per bucket, before the ring accepts them.
	 *
	 * @var array<string,int>
	 */
	private static array $pending = array();

	/**
	 * Refusals seen in this request, per claimed crawler marker.
	 *
	 * @var array<string,int>
	 */
	private static array $pendingBots = array();

	/**
	 * Builds the store.
	 *
	 * @param SettingsRepositoryInterface $settings Retention window.
	 * @param ClockInterface              $clock Time source, so a test can move the day.
	 */
	public function __construct(
		private readonly SettingsRepositoryInterface $settings,
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Counts one refusal. Never does I/O on the cache path, never more than once a minute without one.
	 *
	 * @param string      $bucket Which rule refused it.
	 * @param string|null $marker Crawler marker the client claimed.
	 * @param int         $count How many refusals this call stands for.
	 * @return void
	 */
	public function record( string $bucket, ?string $marker = null, int $count = 1 ): void {
		$bucket = \in_array( $bucket, self::BUCKETS, true ) ? $bucket : 'tuning';
		$marker = self::cleanMarker( $marker );

		if ( $this->hasPersistentCache() ) {
			$this->bump( $bucket . ':-', $count );

			if ( '-' !== $marker ) {
				$this->bump( 'list:' . $marker, $count );
			}

			// The ring still has to learn about it eventually, or yesterday disappears with the cache.
			$this->foldIntoRing();

			return;
		}

		self::$pending[ $bucket ] = ( self::$pending[ $bucket ] ?? 0 ) + $count;

		if ( '-' !== $marker ) {
			self::$pendingBots[ $marker ] = ( self::$pendingBots[ $marker ] ?? 0 ) + $count;
		}

		$this->foldIntoRing();
	}

	/**
	 * Counts for the last N days.
	 *
	 * @param int $days Window, clamped to 1..30.
	 * @return array{list:int,flood:int,tuning:int,would:int,bots:array<string,int>,bytes:int,sampled:bool}
	 */
	public function summary( int $days ): array {
		$days  = \max( 1, \min( self::DAYS, $days ) );
		$ring  = $this->ring();
		$today = $this->today();
		$out   = array(
			'list'    => 0,
			'flood'   => 0,
			'tuning'  => 0,
			'would'   => 0,
			'bots'    => array(),
			'bytes'   => 0,
			'sampled' => ! $this->hasPersistentCache(),
		);

		$window = \array_slice( $ring, -$days, null, true );

		foreach ( $window as $day ) {
			foreach ( self::BUCKETS as $bucket ) {
				$out[ $bucket ] += (int) ( $day[ $bucket ] ?? 0 );
			}

			foreach ( (array) ( $day['bots'] ?? array() ) as $marker => $count ) {
				$out['bots'][ (string) $marker ] = ( $out['bots'][ (string) $marker ] ?? 0 ) + (int) $count;
			}
		}

		if ( $this->hasPersistentCache() ) {
			$this->addLive( $out, $window[ $today ] ?? array() );
		}

		\arsort( $out['bots'] );
		$out['bots'] = \array_slice( $out['bots'], 0, 5, true );

		// Only what was refused actually saved a page build; a "would have" estimate is not a saving.
		$out['bytes'] = ( $out['list'] + $out['flood'] + $out['tuning'] ) * self::ESTIMATED_PAGE_BYTES;

		return $out;
	}

	/**
	 * Removes the ring and the lock options — what the privacy eraser runs.
	 *
	 * @return int Rows removed.
	 */
	public static function reset(): int {
		self::$pending     = array();
		self::$pendingBots = array();

		$removed = self::purgeLocks();

		if ( \function_exists( 'delete_option' ) ) {
			\delete_option( self::OPTION );
		}

		return $removed;
	}

	/**
	 * Removes the per-minute lock options; the ring trims itself on write (ADR-109).
	 *
	 * @return int Rows removed.
	 */
	public static function purgeLocks(): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) || ! \property_exists( $wpdb, 'options' ) ) {
			return 0;
		}

		$like  = \method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( self::LOCK_PREFIX ) . '%' : self::LOCK_PREFIX . '%';
		$query = $wpdb->prepare( 'DELETE FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $like );
		$rows  = \is_string( $query ) ? $wpdb->query( $query ) : 0;

		return \is_int( $rows ) ? $rows : 0;
	}

	/**
	 * Folds counters into the ring, at most once a minute per site.
	 *
	 * @return void
	 */
	private function foldIntoRing(): void {
		if ( ! $this->lock() ) {
			return;
		}

		$ring  = $this->ring();
		$today = $this->today();
		$entry = $ring[ $today ] ?? array(
			'list'   => 0,
			'flood'  => 0,
			'tuning' => 0,
			'would'  => 0,
			'bots'   => array(),
		);

		if ( $this->hasPersistentCache() ) {
			$this->takeFromCache( $entry );
		} else {
			$this->takeFromPending( $entry );
		}

		$ring[ $today ] = $entry;
		$ring           = $this->trim( $ring );

		$this->write( $ring );
	}

	/**
	 * Moves cache counters into the day entry, atomically decrementing what was moved.
	 *
	 * @param array<string,mixed> $entry Day entry.
	 * @return void
	 */
	private function takeFromCache( array &$entry ): void {
		foreach ( self::BUCKETS as $bucket ) {
			$key              = self::cacheKey( $bucket . ':-' );
			$value            = $this->cacheGet( $key );
			$entry[ $bucket ] = (int) $entry[ $bucket ] + $value;

			if ( $value > 0 ) {
				$this->cacheCut( $key, $value );
			}
		}

		foreach ( GoodBots::markers() as $marker ) {
			$key   = self::cacheKey( 'list:' . $marker );
			$value = $this->cacheGet( $key );

			if ( $value > 0 ) {
				$entry['bots'][ $marker ] = (int) ( $entry['bots'][ $marker ] ?? 0 ) + $value;
				$this->cacheCut( $key, $value );
			}
		}
	}

	/**
	 * Moves the request's own counters into the day entry.
	 *
	 * @param array<string,mixed> $entry Day entry.
	 * @return void
	 */
	private function takeFromPending( array &$entry ): void {
		foreach ( self::$pending as $bucket => $count ) {
			$entry[ $bucket ] = (int) $entry[ $bucket ] + $count;
		}

		foreach ( self::$pendingBots as $marker => $count ) {
			$entry['bots'][ $marker ] = (int) ( $entry['bots'][ $marker ] ?? 0 ) + $count;
		}

		self::$pending     = array();
		self::$pendingBots = array();
	}

	/**
	 * Cache counters that have not been folded yet, added to a summary.
	 *
	 * @param array<string,mixed> $out Summary being built.
	 * @param array<string,mixed> $folded Today's entry as already stored.
	 * @return void
	 */
	private function addLive( array &$out, array $folded ): void {
		unset( $folded );

		foreach ( self::BUCKETS as $bucket ) {
			$out[ $bucket ] += $this->cacheGet( self::cacheKey( $bucket . ':-' ) );
		}

		foreach ( GoodBots::markers() as $marker ) {
			$value = $this->cacheGet( self::cacheKey( 'list:' . $marker ) );

			if ( $value > 0 ) {
				$out['bots'][ $marker ] = ( $out['bots'][ $marker ] ?? 0 ) + $value;
			}
		}
	}

	/**
	 * Whether the fold may run now.
	 *
	 * @return bool
	 */
	private function lock(): bool {
		if ( $this->hasPersistentCache() ) {
			if ( $this->holding ) {
				return true;
			}

			$this->holding = $this->cacheAdd( self::LOCK_PREFIX . 'minute', 1, 60 );

			return $this->holding;
		}

		if ( $this->holding ) {
			return true;
		}

		if ( ! \function_exists( 'add_option' ) ) {
			return false;
		}

		// `add_option` is an INSERT IGNORE under the hood: exactly the test-and-set this needs, and the
		// per-minute name means the key expires by being irrelevant (and is swept by `HOOK_PURGE`).
		$this->holding = \add_option( self::LOCK_PREFIX . \intdiv( $this->clock->now()->getTimestamp(), 60 ), 1, '', false );

		return $this->holding;
	}

	/**
	 * The ring as stored.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function ring(): array {
		if ( ! \function_exists( 'get_option' ) ) {
			return array();
		}

		$stored = \get_option( self::OPTION, array() );

		return \is_array( $stored ) ? $stored : array();
	}

	/**
	 * Writes the ring back.
	 *
	 * @param array<string,array<string,mixed>> $ring Ring.
	 * @return void
	 */
	private function write( array $ring ): void {
		if ( ! \function_exists( 'update_option' ) ) {
			return;
		}

		\update_option( self::OPTION, $ring, false );
	}

	/**
	 * Keeps the ring at the documented depth, never deeper than the retention window.
	 *
	 * @param array<string,array<string,mixed>> $ring Ring.
	 * @return array<string,array<string,mixed>>
	 */
	private function trim( array $ring ): array {
		$limit = \min( self::DAYS, \max( 1, $this->settings->get( SettingKey::RetentionDays )->asInt() ) );

		return \array_slice( $ring, -$limit, null, true );
	}

	/**
	 * Today's key.
	 *
	 * @return string
	 */
	private function today(): string {
		return $this->clock->now()->format( 'Y-m-d' );
	}

	/**
	 * Whether counters may live in the object cache.
	 *
	 * Protected rather than private so a test can exercise both counting modes without a WordPress
	 * install: the difference between "exact" and "sampled" is the one thing this class must not lie about.
	 *
	 * @return bool
	 */
	protected function hasPersistentCache(): bool {
		return \function_exists( 'wp_using_ext_object_cache' ) && \wp_using_ext_object_cache();
	}

	/**
	 * Adds a cache counter if absent.
	 *
	 * @param string $key Counter key.
	 * @param int    $value Initial value.
	 * @param int    $ttl Lifetime in seconds.
	 * @return bool
	 */
	protected function cacheAdd( string $key, int $value, int $ttl ): bool {
		return \wp_cache_add( $key, $value, self::CACHE_GROUP, $ttl );
	}

	/**
	 * Reads a cache counter.
	 *
	 * @param string $key Counter key.
	 * @return int
	 */
	protected function cacheGet( string $key ): int {
		return (int) \wp_cache_get( $key, self::CACHE_GROUP );
	}

	/**
	 * Increments a cache counter.
	 *
	 * @param string $key Counter key.
	 * @param int    $count Amount.
	 * @return void
	 */
	protected function cacheIncrement( string $key, int $count ): void {
		\wp_cache_incr( $key, $count, self::CACHE_GROUP );
	}

	/**
	 * Decrements a cache counter by what was folded into the ring.
	 *
	 * @param string $key Counter key.
	 * @param int    $count Amount.
	 * @return void
	 */
	protected function cacheCut( string $key, int $count ): void {
		\wp_cache_decr( $key, $count, self::CACHE_GROUP );
	}

	/**
	 * Adds to a cache counter, creating it on the first writer.
	 *
	 * @param string $suffix Bucket and marker.
	 * @param int    $count Amount.
	 * @return void
	 */
	private function bump( string $suffix, int $count ): void {
		$key = self::cacheKey( $suffix );

		if ( ! $this->cacheAdd( $key, $count, 2 * 86400 ) ) {
			$this->cacheIncrement( $key, $count );
		}
	}

	/**
	 * Cache key for one counter.
	 *
	 * @param string $suffix Bucket and marker.
	 * @return string
	 */
	private static function cacheKey( string $suffix ): string {
		return 'antispam_early_c_' . \substr( \hash( 'sha256', $suffix ), 0, 40 );
	}

	/**
	 * A marker safe to store; `-` when the client claimed nothing known.
	 *
	 * @param string|null $marker Marker.
	 * @return string
	 */
	private static function cleanMarker( ?string $marker ): string {
		if ( null === $marker ) {
			return '-';
		}

		$clean = \strtolower( \trim( $marker ) );

		return 1 === \preg_match( '/^[a-z0-9-]{2,32}$/', $clean ) ? $clean : '-';
	}
}
