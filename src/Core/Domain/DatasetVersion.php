<?php
/**
 * Version of a bundled dataset, used to invalidate caches (ADR-001).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Opaque but comparable version: a date stamp, a semver or a content hash.
 */
final class DatasetVersion {

	/**
	 * Version string.
	 *
	 * @var string
	 */
	private readonly string $value;

	/**
	 * Use fromString().
	 *
	 * @param string $value Validated version.
	 */
	private function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * Builds a version.
	 *
	 * @param string $value 1..64 chars of [A-Za-z0-9._-].
	 * @return self
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public static function fromString( string $value ): self {
		if ( 1 !== \preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $value ) ) {
			throw new InvalidArgumentException( 'Dataset version must be 1..64 chars of [A-Za-z0-9._-].' );
		}

		return new self( $value );
	}

	/**
	 * Version string.
	 *
	 * @return string
	 */
	public function value(): string {
		return $this->value;
	}

	/**
	 * Equality.
	 *
	 * @param self $other Other version.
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
