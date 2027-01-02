<?php
/**
 * A typed setting value — no `mixed` in the port surface (ADR-007).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use RuntimeException;

/**
 * Exactly one of int, bool or string; asking for the wrong kind is a programming error.
 */
final class SettingValue {

	/**
	 * Wrapped scalar.
	 *
	 * @var int|bool|string
	 */
	private readonly int|bool|string $value;

	/**
	 * Use one of the named constructors.
	 *
	 * @param int|bool|string $value Scalar value.
	 */
	private function __construct( int|bool|string $value ) {
		$this->value = $value;
	}

	/**
	 * Integer setting.
	 *
	 * @param int $value Value.
	 * @return self
	 */
	public static function fromInt( int $value ): self {
		return new self( $value );
	}

	/**
	 * Boolean setting.
	 *
	 * @param bool $value Value.
	 * @return self
	 */
	public static function fromBool( bool $value ): self {
		return new self( $value );
	}

	/**
	 * String setting.
	 *
	 * @param string $value Value.
	 * @return self
	 */
	public static function fromString( string $value ): self {
		return new self( $value );
	}

	/**
	 * Kind name: "int", "bool" or "string".
	 *
	 * @return string
	 */
	public function kind(): string {
		return \get_debug_type( $this->value );
	}

	/**
	 * Value as integer.
	 *
	 * @return int
	 *
	 * @throws RuntimeException When the argument is invalid.
	 */
	public function asInt(): int {
		if ( \is_int( $this->value ) ) {
			return $this->value;
		}

		if ( \is_string( $this->value ) && 1 === \preg_match( '/^-?\d+\z/', $this->value ) ) {
			return (int) $this->value;
		}

		throw new RuntimeException( 'Setting value is not an integer.' );
	}

	/**
	 * Value as boolean.
	 *
	 * @return bool
	 *
	 * @throws RuntimeException When the argument is invalid.
	 */
	public function asBool(): bool {
		if ( \is_bool( $this->value ) ) {
			return $this->value;
		}

		if ( \is_int( $this->value ) ) {
			return 1 === $this->value;
		}

		if ( \in_array( \strtolower( $this->value ), array( '1', 'true', 'yes', 'on' ), true ) ) {
			return true;
		}

		if ( \in_array( \strtolower( $this->value ), array( '0', 'false', 'no', 'off' ), true ) ) {
			return false;
		}

		throw new RuntimeException( 'Setting value is not a boolean.' );
	}

	/**
	 * Value as string.
	 *
	 * @return string
	 */
	public function asString(): string {
		if ( \is_string( $this->value ) ) {
			return $this->value;
		}

		return \is_bool( $this->value ) ? ( $this->value ? '1' : '0' ) : (string) $this->value;
	}

	/**
	 * Value equality, including kind.
	 *
	 * @param self $other Other value.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->value === $other->value;
	}
}
