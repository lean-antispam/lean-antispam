<?php
/**
 * Decorator: caches successful reputation lookups (ADR-004).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;

/**
 * Failures are never cached: a provider outage must not turn into a sticky "unknown" verdict.
 */
final class CachingReputationProvider implements ReputationProviderInterface {

	/**
	 * Builds the decorator.
	 *
	 * @param ReputationProviderInterface $inner Inner provider.
	 * @param CacheInterface              $cache Cache port.
	 * @param int                         $ttlSeconds Cache lifetime, ≥ 1.
	 */
	public function __construct(
		private readonly ReputationProviderInterface $inner,
		private readonly CacheInterface $cache,
		private readonly int $ttlSeconds = 86400
	) {
	}

	/**
	 * Identity includes the TTL so a policy change invalidates old entries.
	 *
	 * @return string
	 */
	public function hashCode(): string {
		return $this->inner->hashCode() . ':ttl' . $this->ttlSeconds;
	}

	/**
	 * Looks up through the cache.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		$key = $this->cacheKey( $ip, $email );

		$cached = $this->cache->get( $key );

		if ( $cached instanceof \AntiSpam\Core\Domain\ReputationRecord ) {
			return Result::ok( $cached );
		}

		$result = $this->inner->lookup( $ip, $email );

		if ( $result->isOk() ) {
			$this->cache->set( $key, $result->unwrap(), $this->ttlSeconds );
		}

		return $result;
	}

	/**
	 * Cache key derived from hashes, so no address or IP is ever stored in a key.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @return string
	 */
	private function cacheKey( IpAddress $ip, ?EmailAddress $email ): string {
		$material = $this->inner->hashCode() . '|' . (string) $ip . '|' . ( null === $email ? '' : $email->normalized() );

		return 'rep:' . \substr( \hash( 'sha256', $material ), 0, 32 );
	}
}
