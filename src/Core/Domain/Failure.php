<?php
/**
 * Machine-readable description of an expected failure (ADR-006).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Codes are stable and greppable; details must never contain personal data.
 */
final class Failure {

	/**
	 * Stable failure code.
	 *
	 * @var string
	 */
	private readonly string $code;

	/**
	 * Free-form, non-PII detail for logs.
	 *
	 * @var string
	 */
	private readonly string $detail;

	/**
	 * Builds a failure.
	 *
	 * @param string $code Lowercase dotted code, e.g. "reputation.timeout".
	 * @param string $detail Non-PII detail for logs.
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public function __construct( string $code, string $detail = '' ) {
		if ( 1 !== \preg_match( '/^[a-z][a-z0-9_.]{1,63}$/', $code ) ) {
			throw new InvalidArgumentException( 'Failure code must be lowercase dotted, e.g. "reputation.timeout".' );
		}

		$this->code   = $code;
		$this->detail = $detail;
	}

	/**
	 * Code accessor.
	 *
	 * @return string
	 */
	public function code(): string {
		return $this->code;
	}

	/**
	 * Detail accessor.
	 *
	 * @return string
	 */
	public function detail(): string {
		return $this->detail;
	}

	/**
	 * Codes match and details match.
	 *
	 * @param self $other Other failure.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->code === $other->code && $this->detail === $other->detail;
	}

	/**
	 * "code: detail" for logs.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return '' === $this->detail ? $this->code : $this->code . ': ' . $this->detail;
	}
}
