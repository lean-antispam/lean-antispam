<?php
/**
 * Identifier of a bundled dataset.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Value object, not an enum (ADR-016): datasets are data and arrive without code changes.
 */
final class DatasetId {

	/**
	 * Dataset slug.
	 *
	 * @var string
	 */
	private readonly string $value;

	/**
	 * Use fromString().
	 *
	 * @param string $value Validated slug.
	 */
	private function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * Builds a dataset id.
	 *
	 * @param string $value Slug matching /^[a-z][a-z0-9.-]{1,47}$/.
	 * @return self
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public static function fromString( string $value ): self {
		if ( 1 !== \preg_match( '/^[a-z][a-z0-9.-]{1,47}$/', $value ) ) {
			throw new InvalidArgumentException( 'Dataset id must be a lowercase slug.' );
		}

		return new self( $value );
	}

	/**
	 * Slug value.
	 *
	 * @return string
	 */
	public function value(): string {
		return $this->value;
	}

	/**
	 * Equality.
	 *
	 * @param self $other Other id.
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
