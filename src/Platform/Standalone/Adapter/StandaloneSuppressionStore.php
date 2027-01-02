<?php
/**
 * Allow-list for a database-less host: hashed subjects in the injected PSR-16 cache, with expiry.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\CacheInterface;
use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use Psr\Clock\ClockInterface;

/**
 * Only the salted HMAC of the subject is stored — never the address it came from — and expiry is
 * checked on read, because a cache is allowed to keep an entry past its TTL.
 */
final class StandaloneSuppressionStore implements SuppressionStoreInterface {

	/**
	 * Cache key prefix.
	 */
	private const PREFIX = 'antispam.suppress.';

	/**
	 * Stored value meaning "never expires".
	 */
	private const PERMANENT = 0;

	/**
	 * Builds the store.
	 *
	 * @param CacheInterface $cache Entry storage.
	 * @param ClockInterface $clock Injected clock.
	 * @param string         $salt Salt for subject hashing.
	 * @param int            $ttlDays Default lifetime, 0 for permanent.
	 */
	public function __construct(
		private readonly CacheInterface $cache,
		private readonly ClockInterface $clock,
		private readonly string $salt,
		private readonly int $ttlDays = 0
	) {
	}

	/**
	 * Whether the subject is suppressed.
	 *
	 * @param Subject $subject Hashed subject.
	 * @param Context $context Ambient facts.
	 * @return bool
	 */
	public function isSuppressed( Subject $subject, Context $context ): bool {
		unset( $context );

		$key     = self::PREFIX . $subject->hash( $this->salt );
		$expires = $this->cache->get( $key );

		if ( ! \is_int( $expires ) ) {
			return false;
		}

		if ( self::PERMANENT === $expires ) {
			return true;
		}

		if ( $expires <= $this->clock->now()->getTimestamp() ) {
			$this->cache->delete( $key );

			return false;
		}

		return true;
	}

	/**
	 * Adds a suppression.
	 *
	 * @param Subject $subject Hashed subject.
	 * @param Context $context Ambient facts.
	 * @param Reason  $reason Why it was suppressed.
	 * @return void
	 */
	public function suppress( Subject $subject, Context $context, Reason $reason ): void {
		unset( $context, $reason );

		$key = self::PREFIX . $subject->hash( $this->salt );

		if ( $this->ttlDays <= 0 ) {
			$this->cache->set( $key, self::PERMANENT );

			return;
		}

		$ttl = $this->ttlDays * \DAY_IN_SECONDS;

		$this->cache->set( $key, $this->clock->now()->getTimestamp() + $ttl, $ttl );
	}
}
