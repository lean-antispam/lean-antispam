<?php
/**
 * Process-local PSR-16 cache used by tests and the standalone adapter.
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use AntiSpam\Core\Contract\CacheInterface;
use DateInterval;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * TTL handling is clock-driven, so expiry behaviour is testable without sleeping (T9.6).
 */
final class InMemoryCache implements CacheInterface {

	/**
	 * Stored entries: key => [value, expiry timestamp or null].
	 *
	 * @var array<string, array{0:mixed,1:int|null}>
	 */
	private array $entries = array();

	/**
	 * Builds a cache.
	 *
	 * @param ClockInterface $clock Injected clock.
	 */
	public function __construct( private readonly ClockInterface $clock ) {
	}

	/**
	 * Reads a value.
	 *
	 * @param string $key Cache key.
	 * @param mixed  $fallback Fallback.
	 * @return mixed
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		if ( ! isset( $this->entries[ $key ] ) ) {
			return $fallback;
		}

		[ $value, $expiresAt ] = $this->entries[ $key ];

		if ( null !== $expiresAt && $expiresAt <= $this->now() ) {
			unset( $this->entries[ $key ] );

			return $fallback;
		}

		return $value;
	}

	/**
	 * Writes a value.
	 *
	 * @param string                $key Cache key.
	 * @param mixed                 $value Value.
	 * @param null|int|DateInterval $ttl Lifetime.
	 * @return bool
	 */
	public function set( string $key, mixed $value, null|int|DateInterval $ttl = null ): bool {
		$this->entries[ $key ] = array( $value, $this->expiry( $ttl ) );

		return true;
	}

	/**
	 * Deletes a key.
	 *
	 * @param string $key Cache key.
	 * @return bool
	 */
	public function delete( string $key ): bool {
		unset( $this->entries[ $key ] );

		return true;
	}

	/**
	 * Empties the cache.
	 *
	 * @return bool
	 */
	public function clear(): bool {
		$this->entries = array();

		return true;
	}

	/**
	 * Reads many keys.
	 *
	 * @param iterable<mixed,mixed> $keys Keys.
	 * @param mixed                 $fallback Fallback value.
	 * @return array<string,mixed>
	 */
	public function getMultiple( iterable $keys, mixed $fallback = null ): iterable {
		$values = array();

		foreach ( $keys as $key ) {
			if ( ! \is_string( $key ) ) {
				continue;
			}

			$values[ $key ] = $this->get( $key, $fallback );
		}

		return $values;
	}

	/**
	 * Writes many keys.
	 *
	 * @param iterable<mixed,mixed> $values Values keyed by cache key.
	 * @param null|int|DateInterval $ttl Lifetime.
	 * @return bool
	 */
	public function setMultiple( iterable $values, null|int|DateInterval $ttl = null ): bool {
		foreach ( $values as $key => $value ) {
			if ( ! \is_string( $key ) ) {
				continue;
			}

			$this->set( $key, $value, $ttl );
		}

		return true;
	}

	/**
	 * Deletes many keys.
	 *
	 * @param iterable<mixed,mixed> $keys Keys.
	 * @return bool
	 */
	public function deleteMultiple( iterable $keys ): bool {
		foreach ( $keys as $key ) {
			if ( ! \is_string( $key ) ) {
				continue;
			}

			$this->delete( $key );
		}

		return true;
	}

	/**
	 * Whether a non-expired entry exists.
	 *
	 * @param string $key Cache key.
	 * @return bool
	 */
	public function has( string $key ): bool {
		return null !== $this->get( $key );
	}

	/**
	 * Absolute expiry for a TTL.
	 *
	 * @param null|int|DateInterval $ttl Lifetime.
	 * @return int|null
	 */
	private function expiry( null|int|DateInterval $ttl ): ?int {
		if ( null === $ttl ) {
			return null;
		}

		if ( $ttl instanceof DateInterval ) {
			$now = new DateTimeImmutable( '@' . $this->now() );

			return $now->add( $ttl )->getTimestamp();
		}

		return $ttl > 0 ? $this->now() + $ttl : $this->now();
	}

	/**
	 * Current unix timestamp.
	 *
	 * @return int
	 */
	private function now(): int {
		return $this->clock->now()->getTimestamp();
	}
}
