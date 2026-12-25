<?php
/**
 * Licence ids a vendor has refunded or revoked (ADR-065).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use DateTimeImmutable;

/**
 * A refund cannot be pushed to a site that never calls home, so revocation is a **list** the plugin
 * receives with the datasets. Only ids are stored — no customer, no address, no plan — and an
 * undated list is worthless: an old copy would revoke a licence forever, so the loader refuses one.
 */
final class RevocationList {

	/**
	 * Revoked ids, as a set for O(1) lookups.
	 *
	 * @var array<string,true>
	 */
	private readonly array $ids;

	/**
	 * Use fromEntries()/empty().
	 *
	 * @param array<string,true>     $ids Revoked ids.
	 * @param DateTimeImmutable|null $updatedAt When the vendor published the list.
	 * @param int                    $sequence Monotonic publication number, 0 when the list has none.
	 */
	private function __construct(
		array $ids,
		private readonly ?DateTimeImmutable $updatedAt,
		private readonly int $sequence = 0
	) {
		$this->ids = $ids;
	}

	/**
	 * Builds a list from raw ids.
	 *
	 * @param iterable<mixed>        $ids Ids; anything that is not a string is ignored.
	 * @param DateTimeImmutable|null $updatedAt Publication date.
	 * @param int                    $sequence Monotonic publication number (ADR-074).
	 * @return self
	 */
	public static function fromEntries( iterable $ids, ?DateTimeImmutable $updatedAt = null, int $sequence = 0 ): self {
		$set = array();

		foreach ( $ids as $id ) {
			if ( \is_string( $id ) && '' !== $id ) {
				$set[ $id ] = true;
			}
		}

		return new self( $set, $updatedAt, \max( 0, $sequence ) );
	}

	/**
	 * Nothing revoked.
	 *
	 * @return self
	 */
	public static function empty(): self {
		return new self( array(), null );
	}

	/**
	 * Whether a licence id was revoked.
	 *
	 * @param string $licenseId Id from the key's payload.
	 * @return bool
	 */
	public function isRevoked( string $licenseId ): bool {
		return '' !== $licenseId && isset( $this->ids[ $licenseId ] );
	}

	/**
	 * Publication date of the list, or null when it came from nowhere.
	 *
	 * @return DateTimeImmutable|null
	 */
	public function updatedAt(): ?DateTimeImmutable {
		return $this->updatedAt;
	}

	/**
	 * Monotonic publication number: a lower one is a replay and must be refused (ADR-074).
	 *
	 * @return int Zero when the list carries no sequence at all.
	 */
	public function sequence(): int {
		return $this->sequence;
	}

	/**
	 * How many ids the list carries.
	 *
	 * @return int
	 */
	public function count(): int {
		return \count( $this->ids );
	}
}
