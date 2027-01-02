<?php
/**
 * ADR-078 — what a site owner types must mean what it looks like, and nothing more.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Support\GlobPattern;
use PHPUnit\Framework\TestCase;

/**
 * Two wildcards, anchored at both ends, everything else literal.
 */
final class GlobPatternTest extends TestCase {

	/**
	 * Exact patterns match exactly, whatever the case.
	 *
	 * @return void
	 */
	public function test_an_exact_pattern_is_case_insensitive(): void {
		self::assertTrue( GlobPattern::matches( 'spam.example', 'spam.example' ) );
		self::assertTrue( GlobPattern::matches( 'Spam.Example', 'spam.EXAMPLE' ) );
		self::assertFalse( GlobPattern::matches( 'spam.example', 'spam.example.evil' ), 'patterns are anchored' );
		self::assertFalse( GlobPattern::matches( 'spam.example', 'notspam.example' ) );
	}

	/**
	 * `*` spans any run and `?` exactly one character.
	 *
	 * @return void
	 */
	public function test_wildcards_behave_like_globs(): void {
		self::assertTrue( GlobPattern::matches( '*@spam.example', 'bot@spam.example' ) );
		self::assertFalse( GlobPattern::matches( '*@spam.example', 'bot@spam.example.evil' ) );
		self::assertTrue( GlobPattern::matches( '*.example', 'anything.example' ) );
		self::assertTrue( GlobPattern::matches( '20?.0.113.*', '203.0.113.7' ) );
		self::assertFalse( GlobPattern::matches( '20?.0.113.*', '2031.0.113.7' ) );
		self::assertTrue( GlobPattern::matches( '*curl*', 'Mozilla/5.0 curl/8.4.0' ) );
	}

	/**
	 * Regex metacharacters typed by an owner are escaped, not executed.
	 *
	 * @return void
	 */
	public function test_regex_metacharacters_are_literal(): void {
		self::assertTrue( GlobPattern::matches( 'a+b@example.com', 'a+b@example.com' ) );
		self::assertFalse( GlobPattern::matches( 'a+b@example.com', 'aab@example.com' ) );
		self::assertTrue( GlobPattern::matches( 'what?(ever)', 'what?(ever)' ) );
	}

	/**
	 * Empty values never match, whatever the pattern says.
	 *
	 * @return void
	 */
	public function test_empty_values_never_match(): void {
		self::assertFalse( GlobPattern::matches( '*', '' ) );
		self::assertFalse( GlobPattern::matches( '', 'anything' ) );
	}

	/**
	 * A pattern has to be usable before it is stored.
	 *
	 * @return void
	 */
	public function test_validation_rejects_empty_long_and_control_characters(): void {
		self::assertTrue( GlobPattern::isValid( 'spam.example' ) );
		self::assertTrue( GlobPattern::isValid( '*@spam.example' ) );
		self::assertFalse( GlobPattern::isValid( '   ' ) );
		self::assertFalse( GlobPattern::isValid( \str_repeat( 'a', GlobPattern::MAX_LENGTH + 1 ) ) );
		self::assertFalse( GlobPattern::isValid( "spam\nexample" ) );
	}
}
