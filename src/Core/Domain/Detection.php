<?php
/**
 * What one detector found: a weight, a reason and non-PII evidence.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Evidence keys/values end up in logs, so they must never carry personal data.
 */
final class Detection {

	/**
	 * Weight in the 0..100 scale.
	 *
	 * @var int
	 */
	private readonly int $weight;

	/**
	 * Non-PII evidence for logs and reports.
	 *
	 * @var array<string,string>
	 */
	private readonly array $evidence;

	/**
	 * Builds a detection.
	 *
	 * @param DetectorKey          $key Detector identity.
	 * @param int                  $weight 0..100 contribution.
	 * @param Reason               $reason Machine-readable reason.
	 * @param array<string,string> $evidence Non-PII facts.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct(
		private readonly DetectorKey $key,
		int $weight,
		private readonly Reason $reason,
		array $evidence = array()
	) {
		if ( $weight < 0 || $weight > 100 ) {
			throw new InvalidArgumentException( 'Detection weight must be within 0..100.' );
		}

		$this->weight   = $weight;
		$this->evidence = $evidence;
	}

	/**
	 * A detector that found nothing.
	 *
	 * @param DetectorKey $key Detector identity.
	 * @return self
	 */
	public static function none( DetectorKey $key ): self {
		return new self( $key, 0, Reason::NotSuppressed );
	}

	/**
	 * Detector identity.
	 *
	 * @return DetectorKey
	 */
	public function key(): DetectorKey {
		return $this->key;
	}

	/**
	 * Contribution to the score.
	 *
	 * @return int
	 */
	public function weight(): int {
		return $this->weight;
	}

	/**
	 * Reason code.
	 *
	 * @return Reason
	 */
	public function reason(): Reason {
		return $this->reason;
	}

	/**
	 * Non-PII evidence.
	 *
	 * @return array<string,string>
	 */
	public function evidence(): array {
		return $this->evidence;
	}

	/**
	 * Whether the detector found anything at all.
	 *
	 * @return bool
	 */
	public function isSignal(): bool {
		return $this->weight > 0;
	}
}
