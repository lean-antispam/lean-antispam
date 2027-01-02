<?php
/**
 * Object-cache slot for one compiled dataset artifact (ADR-091).
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

/**
 * With Redis/Memcached/APCu installed, the 451 KB index is read once per pool instead of once per
 * request. Without one, WordPress' per-request cache makes this a no-op — which is exactly what it
 * should be: an optimisation that is free when the host does not have the thing.
 *
 * Keys carry the manifest hash, so bytes stored under one version can never be served for another.
 */
interface ArtifactCacheInterface {

	/**
	 * Cached artifact bytes, or null when this pool has never seen them.
	 *
	 * @param string $key Cache key, already namespaced and versioned by the caller.
	 * @return string|null
	 */
	public function get( string $key ): ?string;

	/**
	 * Stores artifact bytes for the rest of the pool's life.
	 *
	 * @param string $key Cache key.
	 * @param string $bytes Verified artifact bytes.
	 * @return void
	 */
	public function put( string $key, string $bytes ): void;
}
