<?php
/**
 * Case-insensitive glob matching for site-owned lists (ADR-078).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

/**
 * The whole point is that a site owner can write `*.example.com` in a text field and have it mean what
 * it looks like. So: two wildcards only (`*` any run, `?` one character), anchored at both ends, and
 * everything else literal — no regex entered by a user ever reaches `preg_match()` unescaped.
 */
final class GlobPattern {

	/**
	 * Longest pattern the column and the import accept.
	 */
	public const MAX_LENGTH = 191;

	/**
	 * Whether a pattern is usable at all.
	 *
	 * @param string $pattern Raw pattern.
	 * @return bool
	 */
	public static function isValid( string $pattern ): bool {
		$trimmed = \trim( $pattern );

		if ( '' === $trimmed || \strlen( $trimmed ) > self::MAX_LENGTH ) {
			return false;
		}

		// Control characters have no place in a host, an address or a user agent.
		return 1 !== \preg_match( '/[\x00-\x1F\x7F]/', $trimmed );
	}

	/**
	 * Whether a value matches a pattern.
	 *
	 * @param string $pattern Pattern with optional `*` and `?`.
	 * @param string $value Value to test, e.g. an email address or a user agent.
	 * @return bool
	 */
	public static function matches( string $pattern, string $value ): bool {
		$pattern = \strtolower( \trim( $pattern ) );
		$value   = \strtolower( \trim( $value ) );

		if ( '' === $pattern || '' === $value ) {
			return false;
		}

		$regex = \str_replace(
			array( '\*', '\?' ),
			array( '.*', '.' ),
			\preg_quote( $pattern, '/' )
		);

		return 1 === \preg_match( '/^' . $regex . '$/u', $value );
	}
}
