<?php
/**
 * WordPress rate limiter: an atomic counter in the options table.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- the options table name comes from $wpdb; every value is bound via $wpdb->prepare().

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;
use Psr\Clock\ClockInterface;

/**
 * T9.11: a hundred simultaneous requests must not each read "4 left" and each write "3 left".
 *
 * The counter therefore moves **inside the database** (`option_value = option_value + 1`) and the
 * new value comes back through `LAST_INSERT_ID()`, which is session-local: no read-modify-write
 * window exists for a concurrent request to slip into. The window is part of the option name, so
 * rolling over needs no reset either — the next window is a different row, and the previous one is
 * deleted by whichever request opened the new window.
 */
final class WpRateLimiter implements RateLimiterInterface {

	/**
	 * Option-name prefix; changing it orphans counters, so `purge()` sweeps the same prefix.
	 */
	public const PREFIX = 'antispam_rl_';

	/**
	 * Cache group for the object-cache path (ADR-107).
	 */
	private const CACHE_GROUP = 'antispam_rate';

	/**
	 * Builds the limiter.
	 *
	 * @param ClockInterface $clock Injected clock (ADR-008): window maths stays testable.
	 */
	public function __construct( private readonly ClockInterface $clock ) {
	}

	/**
	 * Consumes one unit from the bucket.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function consume( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		$window = $policy->windowSeconds();
		$now    = $this->clock->now()->getTimestamp();
		$index  = \intdiv( $now, $window );
		$bucket = self::bucket( $key, $index );
		$count  = $this->increment( $bucket, $window );

		if ( $count < 1 ) {
			// No database, or a read-only one: throttle nothing rather than lock the site out.
			return RateLimitResult::allowed( 0 );
		}

		if ( 1 === $count ) {
			// We opened this window, so the previous one is over and its counter can go.
			$this->forget( self::bucket( $key, $index - 1 ) );
		}

		if ( $count > $policy->limit() ) {
			return RateLimitResult::denied( \max( 1, ( ( $index + 1 ) * $window ) - $now ) );
		}

		return RateLimitResult::allowed( \max( 0, $policy->limit() - $count ) );
	}

	/**
	 * Reads the bucket without spending from it (ADR-107).
	 *
	 * One read: a request that is already over its window is refused here, so a flood costs a read
	 * instead of a write — the whole reason the early layer may count at all.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit.
	 * @return RateLimitResult
	 */
	public function peek( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
		$window = $policy->windowSeconds();
		$now    = $this->clock->now()->getTimestamp();
		$index  = \intdiv( $now, $window );
		$count  = $this->read( self::bucket( $key, $index ) );

		if ( null === $count ) {
			// No store at all: nothing has been counted, so nothing is refused.
			return RateLimitResult::allowed( $policy->limit() );
		}

		if ( $count > $policy->limit() ) {
			return RateLimitResult::denied( \max( 1, ( ( $index + 1 ) * $window ) - $now ) );
		}

		return RateLimitResult::allowed( \max( 0, $policy->limit() - $count ) );
	}

	/**
	 * Forgets the current window of one bucket.
	 *
	 * Needed by callers whose counter means "strikes", not "events": a successful login proves the
	 * address is not an attacker, so the strikes it accumulated in this window stop counting
	 * (F3/LoginGuard). Only the current window is deleted — the previous one is already over.
	 *
	 * @param RateLimitKey    $key Bucket key.
	 * @param RateLimitPolicy $policy Shape of the limit; only its window matters here.
	 * @return void
	 */
	public function reset( RateLimitKey $key, RateLimitPolicy $policy ): void {
		$window = $policy->windowSeconds();
		$index  = \intdiv( $this->clock->now()->getTimestamp(), $window );

		$this->forget( self::bucket( $key, $index ) );
	}

	/**
	 * Removes every bucket (uninstall, retention purge).
	 *
	 * Buckets are short-lived by design, but a visitor who stops submitting leaves the last one
	 * behind, and it carries a subject hash — so the purge has to sweep them (T14).
	 *
	 * @return int Number of removed rows.
	 */
	public static function purge(): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) || ! \property_exists( $wpdb, 'options' ) ) {
			return 0;
		}

		$like  = \method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( self::PREFIX ) . '%' : self::PREFIX . '%';
		$query = $wpdb->prepare( 'DELETE FROM ' . $wpdb->options . ' WHERE option_name LIKE %s', $like );

		if ( ! \is_string( $query ) ) {
			return 0;
		}

		$removed = $wpdb->query( $query );

		return \is_int( $removed ) ? $removed : 0;
	}

	/**
	 * Option name for one subject inside one window.
	 *
	 * Only a hash of the key reaches storage; the window index makes every window a fresh row.
	 *
	 * @param RateLimitKey $key Bucket key.
	 * @param int          $index Window index.
	 * @return string
	 */
	private static function bucket( RateLimitKey $key, int $index ): string {
		return self::PREFIX . \substr( \hash( 'sha256', $key->value() ), 0, 32 ) . '_w' . $index;
	}

	/**
	 * Increments the counter and returns its new value.
	 *
	 * `UPDATE … LAST_INSERT_ID(option_value + 1)` first, `INSERT IGNORE` only when the row is not
	 * there yet: on the INSERT branch MySQL overwrites the session's `LAST_INSERT_ID()` with the new
	 * `option_id`, so an upsert would hand the caller the row id instead of the counter — measured on
	 * MariaDB 10.11: a fresh row read back `3` after two other inserts, which the limiter then
	 * treated as "already over the limit" and denied the very first request (ADR-056).
	 *
	 * @param string $bucket Option name.
	 * @return int New count, or 0 when storage refused the write.
	 */
	private function read( string $bucket ): ?int {
		if ( $this->persistentCache() ) {
			$hit = \wp_cache_get( $bucket, self::CACHE_GROUP );

			return \is_numeric( $hit ) ? (int) $hit : 0;
		}

		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'prepare' ) || ! \method_exists( $wpdb, 'get_var' ) || ! \property_exists( $wpdb, 'options' ) ) {
			return null;
		}

		$query = $wpdb->prepare( 'SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s', $bucket );
		$value = \is_string( $query ) ? $wpdb->get_var( $query ) : null;

		return \is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Whether a persistent object cache is available: then a counter costs two cache operations and no
	 * database write at all (ADR-107). Without one, the options row stays the only shared store.
	 *
	 * @return bool
	 */
	private function persistentCache(): bool {
		return \function_exists( 'wp_using_ext_object_cache' ) && \wp_using_ext_object_cache();
	}

	/**
	 * Adds one to a counter that lives in the object cache.
	 *
	 * `wp_cache_add` first so the first writer wins the window (the same reasoning as `WpArtifactCache`),
	 * then `wp_cache_incr`; a backend without atomic increment is written back explicitly rather than
	 * left uncounted.
	 *
	 * @param string $bucket Bucket key.
	 * @param int    $ttl Window length in seconds.
	 * @return int
	 */
	private function incrementInCache( string $bucket, int $ttl ): int {
		$current = \wp_cache_get( $bucket, self::CACHE_GROUP );

		if ( ! \is_numeric( $current ) ) {
			if ( \wp_cache_add( $bucket, 1, self::CACHE_GROUP, \max( 1, $ttl ) ) ) {
				return 1;
			}

			$current = \wp_cache_get( $bucket, self::CACHE_GROUP );
		}

		$incremented = \wp_cache_incr( $bucket, 1, self::CACHE_GROUP );

		if ( \is_numeric( $incremented ) ) {
			return $incremented;
		}

		$next = ( \is_numeric( $current ) ? (int) $current : 0 ) + 1;
		\wp_cache_set( $bucket, $next, self::CACHE_GROUP, \max( 1, $ttl ) );

		return $next;
	}

	/**
	 * Adds one to the bucket.
	 *
	 * @param string $bucket Bucket key.
	 * @param int    $ttl Window length, used only by the cache path.
	 * @return int
	 */
	private function increment( string $bucket, int $ttl ): int {
		if ( $this->persistentCache() ) {
			return $this->incrementInCache( $bucket, $ttl );
		}

		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) || ! \method_exists( $wpdb, 'get_var' ) || ! \property_exists( $wpdb, 'options' ) ) {
			return 0;
		}

		if ( self::isSqlite() ) {
			return $this->incrementOnSqlite( $bucket );
		}

		$inc   = 'UPDATE ' . $wpdb->options . ' SET option_value = LAST_INSERT_ID(option_value + 1) WHERE option_name = %s';
		$query = $wpdb->prepare( $inc, $bucket );

		if ( ! \is_string( $query ) ) {
			return 0;
		}

		$written = $wpdb->query( $query );

		if ( ! \is_int( $written ) ) {
			return 0;
		}

		if ( 0 === $written ) {
			$insert = $wpdb->prepare(
				'INSERT IGNORE INTO ' . $wpdb->options . " (option_name, option_value, autoload) VALUES (%s, 1, 'no')",
				$bucket
			);

			if ( ! \is_string( $insert ) ) {
				return 0;
			}

			$created = $wpdb->query( $insert );

			if ( ! \is_int( $created ) || $created < 0 ) {
				return 0;
			}

			if ( 1 === $created ) {
				// We opened this window; the row holds 1 and there is nothing to read back.
				return 1;
			}

			// Another request opened it between our UPDATE and our INSERT: count its row instead.
			$query   = $wpdb->prepare( $inc, $bucket );
			$written = \is_string( $query ) ? $wpdb->query( $query ) : false;

			if ( ! \is_int( $written ) || $written < 1 ) {
				return 0;
			}
		}

		$count = $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );

		return \is_numeric( $count ) ? (int) $count : 0;
	}


	/**
	 * Whether WordPress runs on the SQLite drop-in (`sqlite-database-integration`).
	 *
	 * The drop-in defines this constant from `db.php` before the plugin's code ever runs, and it is
	 * the only difference that matters here: SQLite has no `LAST_INSERT_ID()` function, so the
	 * MySQL atomic counter cannot be written the same way (found by the T12 SQLite leg).
	 *
	 * @return bool
	 */
	private static function isSqlite(): bool {
		return \defined( 'SQLITE_DB_DROPIN_VERSION' );
	}

	/**
	 * Counter increment for SQLite: the file lock serialises writers, so insert-then-update is safe.
	 *
	 * @param string $bucket Option name.
	 * @return int New count, or 0 when storage refused the write.
	 */
	private function incrementOnSqlite( string $bucket ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) || ! \method_exists( $wpdb, 'get_var' ) || ! \property_exists( $wpdb, 'options' ) ) {
			return 0;
		}

		$insert = $wpdb->prepare(
			'INSERT IGNORE INTO ' . $wpdb->options . " (option_name, option_value, autoload) VALUES (%s, 0, 'no')",
			$bucket
		);

		if ( ! \is_string( $insert ) ) {
			return 0;
		}

		$wpdb->query( $insert );

		$update = $wpdb->prepare(
			'UPDATE ' . $wpdb->options . ' SET option_value = option_value + 1 WHERE option_name = %s',
			$bucket
		);

		if ( ! \is_string( $update ) ) {
			return 0;
		}

		$written = $wpdb->query( $update );

		if ( ! \is_int( $written ) || $written < 1 ) {
			return 0;
		}

		$read  = $wpdb->prepare( 'SELECT option_value FROM ' . $wpdb->options . ' WHERE option_name = %s', $bucket );
		$count = \is_string( $read ) ? $wpdb->get_var( $read ) : null;

		return \is_numeric( $count ) ? (int) $count : 0;
	}

	/**
	 * Deletes one expired bucket.
	 *
	 * @param string $bucket Option name.
	 * @return void
	 */
	private function forget( string $bucket ): void {
		if ( $this->persistentCache() ) {
			\wp_cache_delete( $bucket, self::CACHE_GROUP );
		}

		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) || ! \property_exists( $wpdb, 'options' ) ) {
			return;
		}

		$query = $wpdb->prepare( 'DELETE FROM ' . $wpdb->options . ' WHERE option_name = %s', $bucket );

		if ( \is_string( $query ) ) {
			$wpdb->query( $query );
		}
	}
}
