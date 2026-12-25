<?php
/**
 * Bounded submission text.
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Truncation happens here, once, so no detector can be fed an unbounded payload.
 */
final class Content {

	/**
	 * Default byte cap.
	 */
	public const DEFAULT_MAX_BYTES = 8192;

	/**
	 * Possibly truncated text.
	 *
	 * @var string
	 */
	private readonly string $text;

	/**
	 * Use fromString().
	 *
	 * @param string $text Bounded text.
	 */
	private function __construct( string $text ) {
		$this->text = $text;
	}

	/**
	 * Normalises and bounds the text.
	 *
	 * @param string $raw Raw content.
	 * @param int    $maxBytes Byte budget, must be positive.
	 * @return self
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public static function fromString( string $raw, int $maxBytes = self::DEFAULT_MAX_BYTES ): self {
		if ( $maxBytes < 1 ) {
			throw new InvalidArgumentException( 'Content byte budget must be positive.' );
		}

		if ( \strlen( $raw ) <= $maxBytes ) {
			return new self( $raw );
		}

		$truncated = \substr( $raw, 0, $maxBytes );

		// Drop a trailing partial UTF-8 sequence without requiring mbstring.
		while ( '' !== $truncated && 1 !== \preg_match( '//u', $truncated ) ) {
			$truncated = \substr( $truncated, 0, -1 );
		}

		return new self( $truncated );
	}

	/**
	 * Empty content.
	 *
	 * @return self
	 */
	public static function empty(): self {
		return new self( '' );
	}

	/**
	 * Bounded text.
	 *
	 * @return string
	 */
	public function text(): string {
		return $this->text;
	}

	/**
	 * Byte length.
	 *
	 * @return int
	 */
	public function length(): int {
		return \strlen( $this->text );
	}

	/**
	 * Whitespace-only or empty.
	 *
	 * @return bool
	 */
	public function isBlank(): bool {
		return '' === \trim( $this->text );
	}

	/**
	 * Number of http(s) links — a cheap link-density signal for S2 detectors.
	 *
	 * @return int
	 */
	public function linkCount(): int {
		$matches = \preg_match_all( '#https?://#i', $this->text );

		return false === $matches ? 0 : $matches;
	}

	/**
	 * Bounded text.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->text;
	}
}
