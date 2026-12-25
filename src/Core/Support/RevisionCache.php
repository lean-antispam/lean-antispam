<?php
/**
 * Cache decorator that invalidates itself when settings change.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use DateInterval;

/**
 * Wraps any PSR-16 cache and prefixes keys with the settings revision: a write to the settings
 * repository makes every previously cached value unreachable without a manual flush.
 */
final class RevisionCache implements CacheInterface {

	/**
	 * Builds the decorator.
	 *
	 * @param CacheInterface              $inner Inner cache.
	 * @param SettingsRepositoryInterface $settings Settings port.
	 */
	public function __construct(
		private readonly CacheInterface $inner,
		private readonly SettingsRepositoryInterface $settings
	) {
	}

	/**
	 * Reads a value.
	 *
	 * @param string $key Cache key.
	 * @param mixed  $fallback Fallback value.
	 * @return mixed
	 */
	public function get( string $key, mixed $fallback = null ): mixed {
		return $this->inner->get( $this->namespaced( $key ), $fallback );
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
		return $this->inner->set( $this->namespaced( $key ), $value, $ttl );
	}

	/**
	 * Deletes a value.
	 *
	 * @param string $key Cache key.
	 * @return bool
	 */
	public function delete( string $key ): bool {
		return $this->inner->delete( $this->namespaced( $key ) );
	}

	/**
	 * Clears the whole inner cache.
	 *
	 * @return bool
	 */
	public function clear(): bool {
		return $this->inner->clear();
	}

	/**
	 * Reads many keys.
	 *
	 * @param iterable<string> $keys Keys.
	 * @param mixed            $fallback Fallback value.
	 * @return iterable<string,mixed>
	 */
	public function getMultiple( iterable $keys, mixed $fallback = null ): iterable {
		$values = array();

		foreach ( $keys as $key ) {
			$values[ $key ] = $this->get( $key, $fallback );
		}

		return $values;
	}

	/**
	 * Writes many keys.
	 *
	 * @param iterable<mixed,mixed> $values Values.
	 * @param null|int|DateInterval $ttl Lifetime.
	 * @return bool
	 */
	public function setMultiple( iterable $values, null|int|DateInterval $ttl = null ): bool {
		$ok = true;

		foreach ( $values as $key => $value ) {
			if ( \is_string( $key ) ) {
				$ok = $this->set( $key, $value, $ttl ) && $ok;
			}
		}

		return $ok;
	}

	/**
	 * Deletes many keys.
	 *
	 * @param iterable<mixed,mixed> $keys Keys.
	 * @return bool
	 */
	public function deleteMultiple( iterable $keys ): bool {
		$ok = true;

		foreach ( $keys as $key ) {
			if ( \is_string( $key ) ) {
				$ok = $this->delete( $key ) && $ok;
			}
		}

		return $ok;
	}

	/**
	 * Whether a value exists for the current revision.
	 *
	 * @param string $key Cache key.
	 * @return bool
	 */
	public function has( string $key ): bool {
		return $this->inner->has( $this->namespaced( $key ) );
	}

	/**
	 * Key with the settings revision mixed in.
	 *
	 * @param string $key Cache key.
	 * @return string
	 */
	private function namespaced( string $key ): string {
		return 'r' . $this->settings->revision() . ':' . $key;
	}
}
