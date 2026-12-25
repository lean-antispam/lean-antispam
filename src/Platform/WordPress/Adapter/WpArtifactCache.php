<?php
/**
 * Artifact bytes in the object cache, when the host has one (ADR-091).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Shared\ArtifactCacheInterface;

/**
 * `wp_cache_add`, not `wp_cache_set`: the first writer wins, so a pool shared by many requests never
 * rewrites 451 KB it already holds, and a per-request cache (no persistent backend) simply forgets the
 * value at the end of the request — the file is read again, which is the behaviour without this class.
 */
final class WpArtifactCache implements ArtifactCacheInterface {

	/**
	 * Cache group. Datasets are not per-user data, so they are not tied to a blog id.
	 */
	public const GROUP = 'antispam_datasets';

	/**
	 * Cached artifact bytes, or null when this pool has never seen them.
	 *
	 * @param string $key Cache key.
	 * @return string|null
	 */
	public function get( string $key ): ?string {
		if ( ! \function_exists( 'wp_cache_get' ) ) {
			return null;
		}

		$hit = \wp_cache_get( $key, self::GROUP );

		return \is_string( $hit ) && '' !== $hit ? $hit : null;
	}

	/**
	 * Stores artifact bytes for the rest of the pool's life.
	 *
	 * @param string $key Cache key.
	 * @param string $bytes Verified artifact bytes.
	 * @return void
	 */
	public function put( string $key, string $bytes ): void {
		if ( ! \function_exists( 'wp_cache_add' ) ) {
			return;
		}

		\wp_cache_add( $key, $bytes, self::GROUP );
	}
}
