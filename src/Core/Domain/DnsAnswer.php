<?php
/**
 * Immutable result of one mail-domain lookup.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

/**
 * Carries the status only: record contents are of no use to scoring, and keeping them out means the
 * value object can never leak a host name into a log (ADR-103).
 */
final class DnsAnswer {

	/**
	 * Use the named constructors.
	 *
	 * @param DnsLookupStatus $status Outcome.
	 */
	private function __construct( private readonly DnsLookupStatus $status ) {
	}

	/**
	 * The domain accepts mail.
	 *
	 * @return self
	 */
	public static function deliverable(): self {
		return new self( DnsLookupStatus::Deliverable );
	}

	/**
	 * The domain accepts no mail.
	 *
	 * @return self
	 */
	public static function missing(): self {
		return new self( DnsLookupStatus::Missing );
	}

	/**
	 * The lookup did not establish anything.
	 *
	 * @return self
	 */
	public static function unknown(): self {
		return new self( DnsLookupStatus::Unknown );
	}

	/**
	 * Rebuilds an answer from a cached status value.
	 *
	 * @param DnsLookupStatus $status Outcome.
	 * @return self
	 */
	public static function fromStatus( DnsLookupStatus $status ): self {
		return new self( $status );
	}

	/**
	 * Outcome.
	 *
	 * @return DnsLookupStatus
	 */
	public function status(): DnsLookupStatus {
		return $this->status;
	}

	/**
	 * Whether a mailbox at this domain could exist at all.
	 *
	 * @return bool
	 */
	public function isDeliverable(): bool {
		return DnsLookupStatus::Deliverable === $this->status;
	}
}
