<?php
/**
 * One-way fingerprint of a submission body, so a repeat can be recognised without keeping the text.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

/**
 * Spam campaigns arrive as waves: the same paragraph, sent to a thousand sites, with only the links
 * and names changed. Recognising "this exact text was already stopped here" is what the
 * `content_hash_blocklist` feature sells — but storing the text itself would be storing comment
 * bodies, which this product does not do (ADR-058, ADR-092).
 *
 * So the body is normalised and hashed, and only the hash is written. Normalisation is deliberately
 * blunt (case, whitespace, links, punctuation) so that a campaign which rotates a link or a signature
 * still fingerprints the same; it is deliberately not clever enough to merge two different messages.
 */
final class ContentFingerprint {

	/**
	 * Forwarded chars of the digest. Truncated like every other subject hash in this plugin: 64 bits
	 * is far beyond collision risk for "the same text", and a shorter value is cheaper in the log.
	 */
	public const LENGTH = 16;

	/**
	 * Fingerprint of a body, or an empty string when there is nothing to fingerprint.
	 *
	 * @param string $text Raw body.
	 * @return string 16 hex chars, or '' for a blank body.
	 */
	public static function of( string $text ): string {
		$normalised = self::normalise( $text );

		if ( '' === $normalised ) {
			return '';
		}

		return \substr( \hash( 'sha256', $normalised ), 0, self::LENGTH );
	}

	/**
	 * Whether a value looks like a fingerprint this class produces.
	 *
	 * @param string $value Candidate.
	 * @return bool
	 */
	public static function isValid( string $value ): bool {
		return 1 === \preg_match( '/^[0-9a-f]{' . self::LENGTH . '}\z/', $value );
	}

	/**
	 * The comparable core of a body: lowercase, no links, no punctuation, single spaces.
	 *
	 * Links go first: a campaign rotates them on purpose, and keeping them would make every copy
	 * unique. `@` and `#` are dropped with the rest of the punctuation, because a rotated name or
	 * hashtag is the same trick.
	 *
	 * @param string $text Raw body.
	 * @return string
	 */
	private static function normalise( string $text ): string {
		$lower = \strtolower( $text );

		// Links, bare or in markup, and anything that looks like an address rotation.
		$stripped = (string) \preg_replace( '~https?://\S+|www\.\S+|\S+@\S+\.\S+~i', ' ', $lower );

		// Everything that is not a letter, a digit or a space: punctuation, markup, emoji, markup noise.
		$words = (string) \preg_replace( '~[^\p{L}\p{N}]+~u', ' ', $stripped );

		return \trim( (string) \preg_replace( '~\s+~', ' ', $words ) );
	}
}
