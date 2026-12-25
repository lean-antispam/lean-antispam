<?php
/**
 * Stable identifier of a detector, usable in logs and reports.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * A value object rather than an enum on purpose (ADR-016): third-party detectors must be
 * addable without editing Core (open/closed), which an enum cannot allow.
 */
final class DetectorKey {

	/**
	 * Key value.
	 *
	 * @var string
	 */
	private readonly string $value;

	/**
	 * Use fromString().
	 *
	 * @param string $value Validated key.
	 */
	private function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * Builds a key from a lowercase slug.
	 *
	 * @param string $value Slug matching /^[a-z][a-z0-9_.-]{1,47}$/.
	 * @return self
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public static function fromString( string $value ): self {
		if ( 1 !== \preg_match( '/^[a-z][a-z0-9_.-]{1,47}$/', $value ) ) {
			throw new InvalidArgumentException( 'Detector key must be a lowercase slug (a-z, 0-9, "_", ".", "-"), 2..48 chars.' );
		}

		return new self( $value );
	}

	/**
	 * Validity check without exceptions.
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	public static function isValid( string $value ): bool {
		return 1 === \preg_match( '/^[a-z][a-z0-9_.-]{1,47}$/', $value );
	}

	/**
	 * Key value.
	 *
	 * @return string
	 */
	public function value(): string {
		return $this->value;
	}

	/**
	 * Equality.
	 *
	 * @param self $other Other key.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->value === $other->value;
	}

	/**
	 * String cast.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->value;
	}
}
