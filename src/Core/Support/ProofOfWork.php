<?php
/**
 * Proof of work: the server names a difficulty, the visitor's browser pays for it (ADR-079).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

/**
 * Pure and boring on purpose: `sha256(seed:counter)` must start with `difficulty` zero bits.
 *
 * Why this and not a CAPTCHA: nothing leaves the site, no third party learns that a visitor exists, and
 * a human pays nothing measurable (a browser does ~65k hashes in well under a second). A bot pays the
 * same CPU *per submission*, which is exactly the asymmetry a challenge tier is supposed to create.
 */
final class ProofOfWork {

	/**
	 * Cheapest difficulty worth asking for.
	 */
	public const MIN_DIFFICULTY = 8;

	/**
	 * What the plugin asks for by default: ~16k hashes, invisible on a laptop, annoying in bulk.
	 */
	public const DEFAULT_DIFFICULTY = 14;

	/**
	 * Ceiling, so a site cannot make its own forms unusable by typing a bigger number.
	 */
	public const MAX_DIFFICULTY = 24;

	/**
	 * Whether a difficulty is one the plugin is willing to ask for.
	 *
	 * @param int $difficulty Leading zero bits.
	 * @return bool
	 */
	public static function isDifficulty( int $difficulty ): bool {
		return $difficulty >= self::MIN_DIFFICULTY && $difficulty <= self::MAX_DIFFICULTY;
	}

	/**
	 * Leading zero bits of a digest.
	 *
	 * @param string $hex Lowercase hex digest.
	 * @return int
	 */
	public static function leadingZeroBits( string $hex ): int {
		$bits  = 0;
		$bytes = \strlen( $hex ) / 2;

		for ( $index = 0; $index < $bytes; $index++ ) {
			$byte = \hexdec( \substr( $hex, $index * 2, 2 ) );

			if ( 0 === $byte ) {
				$bits += 8;

				continue;
			}

			// A non-zero byte ends the run: count the zero bits inside it and stop.
			for ( $bit = 7; $bit >= 0; $bit-- ) {
				if ( 0 !== ( (int) $byte & ( 1 << $bit ) ) ) {
					break;
				}

				++$bits;
			}

			break;
		}

		return $bits;
	}

	/**
	 * Whether a counter solves the challenge.
	 *
	 * @param string $seed Server-issued seed.
	 * @param string $counter Counter the client found.
	 * @param int    $difficulty Leading zero bits required.
	 * @return bool
	 */
	public static function matches( string $seed, string $counter, int $difficulty ): bool {
		if ( '' === $seed || '' === $counter || ! \ctype_digit( $counter ) ) {
			return false;
		}

		if ( ! self::isDifficulty( $difficulty ) ) {
			return false;
		}

		return self::leadingZeroBits( \hash( 'sha256', $seed . ':' . $counter ) ) >= $difficulty;
	}

	/**
	 * A counter that solves the challenge — for tests and for the server-side proof that one exists.
	 *
	 * @param string $seed Seed.
	 * @param int    $difficulty Required difficulty.
	 * @param int    $limit How many counters to try.
	 * @return string|null Null when no counter was found within the limit.
	 */
	public static function solve( string $seed, int $difficulty, int $limit = 2000000 ): ?string {
		for ( $counter = 0; $counter < $limit; $counter++ ) {
			$candidate = (string) $counter;

			if ( self::matches( $seed, $candidate, $difficulty ) ) {
				return $candidate;
			}
		}

		return null;
	}
}
