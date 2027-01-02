<?php
/**
 * Test double: in-memory suppression store.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use Psr\Clock\ClockInterface;

/**
 * Reference implementation of the suppression contract: hashes subjects, honours expiry.
 */
final class InMemorySuppressionStore implements SuppressionStoreInterface {

	/**
	 * Stored entries: hash => expiry timestamp or null.
	 *
	 * @var array<string, int|null>
	 */
	private array $entries = array();

	/**
	 * Builds the store.
	 *
	 * @param ClockInterface $clock Injected clock.
	 * @param string         $salt Salt used for hashing.
	 * @param int            $ttlDays Default lifetime, 0 for permanent.
	 */
	public function __construct(
		private readonly ClockInterface $clock,
		private readonly string $salt = 'test-salt',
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

		$key = $subject->hash( $this->salt );

		if ( ! \array_key_exists( $key, $this->entries ) ) {
			return false;
		}

		$expires = $this->entries[ $key ];

		if ( null !== $expires && $expires <= $this->clock->now()->getTimestamp() ) {
			unset( $this->entries[ $key ] );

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

		$this->entries[ $subject->hash( $this->salt ) ] = $this->ttlDays > 0
			? $this->clock->now()->getTimestamp() + ( $this->ttlDays * \DAY_IN_SECONDS )
			: null;
	}

	/**
	 * Number of stored entries.
	 *
	 * @return int
	 */
	public function count(): int {
		return \count( $this->entries );
	}
}
