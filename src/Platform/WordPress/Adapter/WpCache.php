<?php
/**
 * PSR-16 cache over WordPress transients (ADR-270).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\CacheInterface;
use DateInterval;
use DateTimeImmutable;

// phpcs:disable Universal.NamingConventions.NoReservedKeywordParameterNames.defaultFound -- the PSR-16 signatures name the parameter `$default`; renaming it would change the interface contract.

/**
 * Transients, not the object cache: reputation verdicts must survive between requests on a site
 * without a persistent object cache, and a transient is exactly a TTL-keyed value that any host
 * backs. Keys are hashed, so a caller's key never becomes an option name and never exceeds the
 * 172-character limit WordPress imposes.
 */
final class WpCache implements CacheInterface {

	/**
	 * Option-name prefix.
	 */
	private const PREFIX = 'antispam_c_';

	/**
	 * Lifetime used when the caller passes no TTL: a cached verdict must not become permanent.
	 */
	private const DEFAULT_TTL = 86400;

	/**
	 * Reads a value.
	 *
	 * @param string $key Cache key.
	 * @param mixed  $default Value to return on a miss.
	 * @return mixed
	 */
	public function get( string $key, mixed $default = null ): mixed {
		if ( ! \function_exists( 'get_transient' ) ) {
			return $default;
		}

		$value = \get_transient( self::optionName( $key ) );

		return false === $value ? $default : $value;
	}

	/**
	 * Stores a value.
	 *
	 * @param string                $key Cache key.
	 * @param mixed                 $value Value.
	 * @param int|DateInterval|null $ttl Lifetime; null uses one day.
	 * @return bool
	 */
	public function set( string $key, mixed $value, int|DateInterval|null $ttl = null ): bool {
		if ( ! \function_exists( 'set_transient' ) ) {
			return false;
		}

		return \set_transient( self::optionName( $key ), $value, self::seconds( $ttl ) );
	}

	/**
	 * Drops a value.
	 *
	 * @param string $key Cache key.
	 * @return bool
	 */
	public function delete( string $key ): bool {
		if ( ! \function_exists( 'delete_transient' ) ) {
			return false;
		}

		return \delete_transient( self::optionName( $key ) );
	}

	/**
	 * The port has no bulk need: a single key is the whole use case, and clearing every transient
	 * of the site is not something a plugin may do.
	 *
	 * @return bool
	 */
	public function clear(): bool {
		return false;
	}

	/**
	 * Reads several keys.
	 *
	 * @param iterable<mixed> $keys Keys.
	 * @param mixed           $default Value on a miss.
	 * @return iterable<string,mixed>
	 */
	public function getMultiple( iterable $keys, mixed $default = null ): iterable {
		$out = array();

		foreach ( $keys as $key ) {
			$name         = (string) $key;
			$out[ $name ] = $this->get( $name, $default );
		}

		return $out;
	}

	/**
	 * Stores several keys.
	 *
	 * @param iterable<mixed,mixed> $values Values by key.
	 * @param int|DateInterval|null $ttl Lifetime.
	 * @return bool
	 */
	public function setMultiple( iterable $values, int|DateInterval|null $ttl = null ): bool {
		$ok = true;

		foreach ( $values as $key => $value ) {
			$ok = $this->set( (string) $key, $value, $ttl ) && $ok;
		}

		return $ok;
	}

	/**
	 * Drops several keys.
	 *
	 * @param iterable<mixed> $keys Keys.
	 * @return bool
	 */
	public function deleteMultiple( iterable $keys ): bool {
		$ok = true;

		foreach ( $keys as $key ) {
			$ok = $this->delete( (string) $key ) && $ok;
		}

		return $ok;
	}

	/**
	 * Whether a value is stored.
	 *
	 * @param string $key Cache key.
	 * @return bool
	 */
	public function has( string $key ): bool {
		$miss = new \stdClass();

		return $this->get( $key, $miss ) !== $miss;
	}

	/**
	 * Lifetime in seconds.
	 *
	 * @param int|DateInterval|null $ttl Lifetime.
	 * @return int
	 */
	private static function seconds( int|DateInterval|null $ttl ): int {
		if ( $ttl instanceof DateInterval ) {
			$now = new DateTimeImmutable();

			return \max( 1, $now->add( $ttl )->getTimestamp() - $now->getTimestamp() );
		}

		return null === $ttl || $ttl < 1 ? self::DEFAULT_TTL : $ttl;
	}

	/**
	 * Option name for a caller's key: hashed, prefixed, and stable across sites by blog id.
	 *
	 * @param string $key Cache key.
	 * @return string
	 */
	private static function optionName( string $key ): string {
		return self::PREFIX . \substr( \hash( 'sha256', $key ), 0, 32 );
	}
}
