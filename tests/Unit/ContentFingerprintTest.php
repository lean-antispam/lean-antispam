<?php
/**
 * Content fingerprint boundaries (docs/PROMISES.md P-08, ADR-094).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Support\ContentFingerprint;
use PHPUnit\Framework\TestCase;

/**
 * Normalisation is blunt on purpose; every input class it claims to ignore is asserted here.
 */
final class ContentFingerprintTest extends TestCase {

	/**
	 * Case, links, addresses, punctuation, markup and whitespace are all ignored.
	 *
	 * @return void
	 */
	public function test_rotations_of_the_same_text_share_a_fingerprint(): void {
		$base = ContentFingerprint::of( 'Buy CHEAP watches at https://a.example/x — contact me@a.example' );

		self::assertSame( $base, ContentFingerprint::of( 'buy cheap watches at http://b.example/y, contact you@b.example' ) );
		self::assertSame( $base, ContentFingerprint::of( 'BUY   CHEAP   WATCHES   AT   www.c.example   CONTACT   us@c.example!' ) );
		self::assertSame( $base, ContentFingerprint::of( 'buy cheap watches at https://d.example contact x@d.example' ) );

		// Hashtags, mentions and emoji are punctuation to the normaliser.
		self::assertSame( ContentFingerprint::of( 'hello world' ), ContentFingerprint::of( '#hello @world 🎉' ) );
	}

	/**
	 * Different bodies keep different fingerprints; the digest is 16 lowercase hex characters.
	 *
	 * @return void
	 */
	public function test_distinct_bodies_and_format(): void {
		$first = ContentFingerprint::of( 'buy cheap watches' );
		$two   = ContentFingerprint::of( 'buy cheap watches today' );

		self::assertSame( ContentFingerprint::LENGTH, \strlen( $first ) );
		self::assertSame( 16, ContentFingerprint::LENGTH );
		self::assertNotSame( $first, $two );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{16}$/', $first );
	}

	/**
	 * A blank or punctuation-only body has no fingerprint; the validator accepts exactly 16 hex chars.
	 *
	 * @return void
	 */
	public function test_empty_and_validator(): void {
		self::assertSame( '', ContentFingerprint::of( '' ) );
		self::assertSame( '', ContentFingerprint::of( '   ' ) );
		self::assertSame( '', ContentFingerprint::of( '!!! --- @@@' ) );
		self::assertSame( '', ContentFingerprint::of( 'https://only-a-link.example/path' ) );

		$valid = ContentFingerprint::of( 'a normal comment' );

		self::assertTrue( ContentFingerprint::isValid( $valid ) );
		self::assertFalse( ContentFingerprint::isValid( '' ) );
		self::assertFalse( ContentFingerprint::isValid( \substr( $valid, 0, 15 ) ) );
		self::assertFalse( ContentFingerprint::isValid( $valid . 'a' ) );
		self::assertFalse( ContentFingerprint::isValid( \strtoupper( $valid ) ) );
		self::assertFalse( ContentFingerprint::isValid( \str_repeat( 'g', 16 ) ) );
		self::assertFalse( ContentFingerprint::isValid( \str_repeat( 'a', 16 ) . "\n" ) );
	}
}
