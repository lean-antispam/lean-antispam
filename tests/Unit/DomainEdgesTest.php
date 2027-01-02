<?php
/**
 * Boundaries of small Core value objects (docs/TESTING.md T2, T11).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RevocationList;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\Subject;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Limits that protect memory, rate-limit buckets and licence revocation are asserted at their edge.
 */
final class DomainEdgesTest extends TestCase {

	/**
	 * Content keeps everything up to its byte budget, and a zero budget is refused.
	 *
	 * @return void
	 */
	public function test_content_byte_budget(): void {
		$zero = false;

		try {
			Content::fromString( 'x', 0 );
		} catch ( InvalidArgumentException $exception ) {
			$zero = true;
		}

		self::assertTrue( $zero, 'a zero byte budget must be refused' );

		// Exactly at the budget is kept as-is; one byte over is truncated to the budget.
		self::assertSame( 'abcd', Content::fromString( 'abcd', 4 )->text() );
		self::assertSame( 'abcd', Content::fromString( 'abcde', 4 )->text() );
		self::assertSame( 'a', Content::fromString( 'ab', 1 )->text() );
		self::assertSame( '', Content::fromString( '', 1 )->text() );

		// A cut through a multi-byte character drops the partial sequence instead of storing junk.
		self::assertSame( 'a', Content::fromString( "a\u{00E9}", 2 )->text() );
		self::assertSame( "a\u{00E9}", Content::fromString( "a\u{00E9}b", 3 )->text() );
		self::assertSame( 'ab', Content::fromString( "ab\u{00E9}", 3 )->text() );
	}

	/**
	 * The default budget bounds a huge body.
	 *
	 * @return void
	 */
	public function test_content_default_budget_bounds_a_huge_body(): void {
		$content = Content::fromString( \str_repeat( 'a', Content::DEFAULT_MAX_BYTES + 50 ) );

		self::assertSame( Content::DEFAULT_MAX_BYTES, \strlen( $content->text() ) );
	}

	/**
	 * A rate-limit key is built from a hashed subject and a lowercase action word.
	 *
	 * @return void
	 */
	public function test_rate_limit_key_from_subject(): void {
		$subject = Subject::fromIp( IpAddress::fromString( '203.0.113.9' ) );
		$key     = RateLimitKey::fromSubject( $subject, 'comment' );

		$parts = \explode( ':', $key->value() );

		self::assertCount( 3, $parts );
		self::assertSame( $subject->kind(), $parts[0] );
		self::assertSame( 32, \strlen( $parts[1] ) );
		self::assertSame( 'comment', $parts[2] );
		self::assertMatchesRegularExpression( '/^[0-9a-f]{32}$/', $parts[1] );

		foreach ( array( '', 'a', 'Comment', 'two_words_are_fine', \str_repeat( 'a', 33 ), 'with-dash', 'with space' ) as $bad ) {
			$threw = false;

			try {
				RateLimitKey::fromSubject( $subject, $bad );
			} catch ( InvalidArgumentException $exception ) {
				$threw = true;
			}

			if ( \in_array( $bad, array( 'two_words_are_fine' ), true ) ) {
				self::assertFalse( $threw, 'a 18-char lowercase word is a valid action.' );
				continue;
			}

			self::assertTrue( $threw, 'action "' . $bad . '" must be refused' );
		}

		self::assertNotSame( $key->value(), RateLimitKey::fromSubject( $subject, 'registration' )->value() );
	}

	/**
	 * Setting values: numeric strings, booleans and string conversion.
	 *
	 * @return void
	 */
	public function test_setting_value_conversions(): void {
		self::assertSame( 123, SettingValue::fromString( '123' )->asInt() );
		self::assertSame( -5, SettingValue::fromString( '-5' )->asInt() );
		self::assertSame( 7, SettingValue::fromInt( 7 )->asInt() );

		foreach ( array( '12a', "123\n", ' 5', '1.5', '' ) as $bad ) {
			$threw = false;

			try {
				SettingValue::fromString( $bad )->asInt();
			} catch ( RuntimeException $exception ) {
				$threw = true;
			}

			self::assertTrue( $threw, 'asInt() must refuse "' . $bad . '"' );
		}

		self::assertTrue( SettingValue::fromBool( true )->asBool() );
		self::assertFalse( SettingValue::fromBool( false )->asBool() );
		self::assertTrue( SettingValue::fromInt( 1 )->asBool() );
		self::assertFalse( SettingValue::fromInt( 0 )->asBool() );
		self::assertFalse( SettingValue::fromInt( 2 )->asBool() );

		foreach ( array( '1', 'true', 'TRUE', 'Yes', 'on' ) as $truthy ) {
			self::assertTrue( SettingValue::fromString( $truthy )->asBool(), $truthy );
		}

		foreach ( array( '0', 'false', 'FALSE', 'No', 'off' ) as $falsy ) {
			self::assertFalse( SettingValue::fromString( $falsy )->asBool(), $falsy );
		}

		$threw = false;

		try {
			SettingValue::fromString( 'maybe' )->asBool();
		} catch ( RuntimeException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw, 'asBool() must refuse unknown words' );

		self::assertSame( 'plain', SettingValue::fromString( 'plain' )->asString() );
		self::assertSame( '1', SettingValue::fromString( '1' )->asString() );
		self::assertSame( '1', SettingValue::fromBool( true )->asString() );
		self::assertSame( '0', SettingValue::fromBool( false )->asString() );
		self::assertSame( '42', SettingValue::fromInt( 42 )->asString() );
		self::assertSame( 'int', SettingValue::fromInt( 1 )->kind() );
		self::assertSame( 'bool', SettingValue::fromBool( true )->kind() );
		self::assertSame( 'string', SettingValue::fromString( 'x' )->kind() );
		self::assertTrue( SettingValue::fromInt( 1 )->equals( SettingValue::fromInt( 1 ) ) );
		self::assertFalse( SettingValue::fromInt( 1 )->equals( SettingValue::fromString( '1' ) ) );
	}

	/**
	 * A revocation list ignores junk ids, clamps its sequence and reports its contents.
	 *
	 * @return void
	 */
	public function test_revocation_list_edges(): void {
		$date = new DateTimeImmutable( '2026-12-01T00:00:00+00:00' );
		$list = RevocationList::fromEntries( array( 'lic_a', '', 42, null, 'lic_b', 'lic_a' ), $date, 3 );

		self::assertSame( 2, $list->count() );
		self::assertTrue( $list->isRevoked( 'lic_a' ) );
		self::assertTrue( $list->isRevoked( 'lic_b' ) );
		self::assertFalse( $list->isRevoked( 'lic_c' ) );
		self::assertFalse( $list->isRevoked( '' ) );
		self::assertSame( 3, $list->sequence() );
		self::assertSame( $date, $list->updatedAt() );

		$clamped = RevocationList::fromEntries( array( 'lic_x' ), null, -4 );

		self::assertSame( 0, $clamped->sequence() );
		self::assertNull( $clamped->updatedAt() );
		self::assertSame( 1, $clamped->count() );

		$empty = RevocationList::empty();

		self::assertSame( 0, $empty->count() );
		self::assertSame( 0, $empty->sequence() );
		self::assertNull( $empty->updatedAt() );
		self::assertFalse( $empty->isRevoked( 'lic_a' ) );
	}
}
