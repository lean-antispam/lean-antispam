<?php
/**
 * Bucket key for rate limiting.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Keyed by hashed subject plus action, so a UA or header change cannot escape the limit.
 */
final class RateLimitKey {

	/**
	 * Key value.
	 *
	 * @var string
	 */
	private readonly string $value;

	/**
	 * Use fromString()/fromSubject().
	 *
	 * @param string $value Key.
	 */
	private function __construct( string $value ) {
		$this->value = $value;
	}

	/**
	 * Builds a key from an already-safe string.
	 *
	 * @param string $value 1..128 chars of [A-Za-z0-9:_-].
	 * @return self
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public static function fromString( string $value ): self {
		if ( 1 !== \preg_match( '/^[A-Za-z0-9][A-Za-z0-9:_-]{0,127}$/', $value ) ) {
			throw new InvalidArgumentException( 'Rate limit key must be 1..128 chars of [A-Za-z0-9:_-].' );
		}

		return new self( $value );
	}

	/**
	 * Builds a key from a subject and an action name.
	 *
	 * @param Subject $subject Hashed subject.
	 * @param string  $action Action name, e.g. "comment".
	 * @return self
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public static function fromSubject( Subject $subject, string $action ): self {
		if ( 1 !== \preg_match( '/^[a-z_]{2,32}$/', $action ) ) {
			throw new InvalidArgumentException( 'Rate limit action must be a lowercase word.' );
		}

		return new self( $subject->kind() . ':' . \substr( \hash( 'sha256', $subject->value() ), 0, 32 ) . ':' . $action );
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
