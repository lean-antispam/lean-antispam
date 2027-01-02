<?php
/**
 * Result of a reputation lookup.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Confidence is 0..100 so providers with different scales can be normalised by adapters.
 */
final class ReputationRecord {

	/**
	 * Builds a record.
	 *
	 * @param bool                 $spam Whether the subject is known-bad.
	 * @param int                  $confidence 0..100.
	 * @param string               $provider Provider identity for logs.
	 * @param DateTimeImmutable    $observedAt When the provider observed it.
	 * @param array<string,string> $evidence Non-PII facts.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		private readonly bool $spam,
		private readonly int $confidence,
		private readonly string $provider,
		private readonly DateTimeImmutable $observedAt,
		private readonly array $evidence = array()
	) {
		if ( $confidence < 0 || $confidence > 100 ) {
			throw new InvalidArgumentException( 'Reputation confidence must be within 0..100.' );
		}
	}

	/**
	 * Neutral record used when nothing is known.
	 *
	 * @param DateTimeImmutable $now Current time.
	 * @return self
	 */
	public static function unknown( DateTimeImmutable $now ): self {
		return new self( false, 0, 'none', $now );
	}

	/**
	 * Known-bad flag.
	 *
	 * @return bool
	 */
	public function isSpam(): bool {
		return $this->spam;
	}

	/**
	 * Confidence 0..100.
	 *
	 * @return int
	 */
	public function confidence(): int {
		return $this->confidence;
	}

	/**
	 * Provider identity.
	 *
	 * @return string
	 */
	public function provider(): string {
		return $this->provider;
	}

	/**
	 * When the provider observed the subject.
	 *
	 * @return DateTimeImmutable
	 */
	public function observedAt(): DateTimeImmutable {
		return $this->observedAt;
	}

	/**
	 * Non-PII evidence.
	 *
	 * @return array<string,string>
	 */
	public function evidence(): array {
		return $this->evidence;
	}
}
