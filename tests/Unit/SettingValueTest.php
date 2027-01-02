<?php
/**
 * Unit tests for SettingValue (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingValue;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Typed settings conversion, without `mixed` leaking out of the port.
 */
final class SettingValueTest extends TestCase {

	/**
	 * Integers round-trip and report their kind.
	 *
	 * @return void
	 */
	public function test_int_value(): void {
		$value = SettingValue::fromInt( 70 );

		self::assertSame( 70, $value->asInt() );
		self::assertSame( '70', $value->asString() );
		self::assertSame( 'int', $value->kind() );
	}

	/**
	 * Booleans and their common string forms are accepted.
	 *
	 * @return void
	 */
	public function test_bool_value(): void {
		self::assertTrue( SettingValue::fromBool( true )->asBool() );
		self::assertFalse( SettingValue::fromString( 'off' )->asBool() );
		self::assertTrue( SettingValue::fromString( 'YES' )->asBool() );
		self::assertTrue( SettingValue::fromInt( 1 )->asBool() );
		self::assertFalse( SettingValue::fromInt( 0 )->asBool() );
		self::assertSame( '1', SettingValue::fromBool( true )->asString() );
		self::assertSame( '0', SettingValue::fromBool( false )->asString() );
	}

	/**
	 * Numeric strings are read as integers.
	 *
	 * @return void
	 */
	public function test_numeric_string_is_int(): void {
		self::assertSame( 800, SettingValue::fromString( '800' )->asInt() );
		self::assertSame( -5, SettingValue::fromString( '-5' )->asInt() );
	}

	/**
	 * Wrong-kind access throws.
	 *
	 * @return void
	 */
	public function test_wrong_kind_throws(): void {
		$intThrew = false;

		try {
			SettingValue::fromString( 'not-a-number' )->asInt();
		} catch ( RuntimeException $exception ) {
			$intThrew = true;
		}

		$boolThrew = false;

		try {
			SettingValue::fromString( 'maybe' )->asBool();
		} catch ( RuntimeException $exception ) {
			$boolThrew = true;
		}

		self::assertTrue( $intThrew );
		self::assertTrue( $boolThrew );
	}

	/**
	 * Equality includes the kind.
	 *
	 * @return void
	 */
	public function test_equality(): void {
		self::assertTrue( SettingValue::fromInt( 1 )->equals( SettingValue::fromInt( 1 ) ) );
		self::assertFalse( SettingValue::fromInt( 1 )->equals( SettingValue::fromString( '1' ) ) );
	}
}
