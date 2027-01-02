<?php
/**
 * Validated email address with a normalised form used for lookups and hashing.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Normalisation is deliberately simple and predictable: trim, lowercase, single "@".
 */
final class EmailAddress {

	/**
	 * Maximum address length per RFC 5321.
	 */
	private const MAX_LENGTH = 254;

	/**
	 * Normalised address.
	 *
	 * @var string
	 */
	private readonly string $value;

	/**
	 * Use fromString().
	 *
	 * @param string $value Normalised address.
	 */
	private function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * Parses an address.
	 *
	 * @param string $raw Raw input.
	 * @return self
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public static function fromString( string $raw ): self {
		$candidate = \strtolower( \trim( $raw ) );

		if ( \strlen( $candidate ) > self::MAX_LENGTH || false === \filter_var( $candidate, \FILTER_VALIDATE_EMAIL ) ) {
			throw new InvalidArgumentException( 'Not a valid email address.' );
		}

		return new self( $candidate );
	}

	/**
	 * Validity check without exceptions.
	 *
	 * @param string $raw Candidate.
	 * @return bool
	 */
	public static function isValid( string $raw ): bool {
		$candidate = \strtolower( \trim( $raw ) );

		return \strlen( $candidate ) <= self::MAX_LENGTH && false !== \filter_var( $candidate, \FILTER_VALIDATE_EMAIL );
	}

	/**
	 * Normalised address.
	 *
	 * @return string
	 */
	public function normalized(): string {
		return $this->value;
	}

	/**
	 * Part after "@", lowercased.
	 *
	 * @return string
	 */
	public function domain(): string {
		$position = \strrpos( $this->value, '@' );

		return false === $position ? '' : \substr( $this->value, $position + 1 );
	}

	/**
	 * Part before "@".
	 *
	 * @return string
	 */
	public function localPart(): string {
		$position = \strrpos( $this->value, '@' );

		return false === $position ? $this->value : \substr( $this->value, 0, $position );
	}

	/**
	 * Non-reversible identity for storage and federation.
	 *
	 * @param string $salt Per-site secret.
	 * @return string
	 */
	public function hash( string $salt ): string {
		return \hash_hmac( 'sha256', $this->value, $salt );
	}

	/**
	 * Log-safe form: first character plus domain.
	 *
	 * @return string
	 */
	public function masked(): string {
		return \substr( $this->localPart(), 0, 1 ) . '***@' . $this->domain();
	}

	/**
	 * Equality.
	 *
	 * @param self $other Other address.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->value === $other->value;
	}

	/**
	 * Normalised form.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->value;
	}
}
