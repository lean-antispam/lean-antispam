<?php
/**
 * Unit tests for Result and Failure (docs/TESTING.md T2, ADR-006).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Support\Result;
use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * A Result must never be confusable: success carries a value, failure carries a reason.
 */
final class ResultTest extends TestCase {

	/**
	 * Success path.
	 *
	 * @return void
	 */
	public function test_ok_carries_value(): void {
		$result = Result::ok( 42 );

		self::assertTrue( $result->isOk() );
		self::assertFalse( $result->isErr() );
		self::assertSame( 42, $result->unwrap() );
		self::assertNull( $result->failure() );
	}

	/**
	 * Failure path.
	 *
	 * @return void
	 */
	public function test_err_carries_failure(): void {
		$failure = new Failure( 'reputation.timeout', 'no answer in 800ms' );
		$result  = Result::err( $failure );

		self::assertTrue( $result->isErr() );
		self::assertSame( $failure, $result->failure() );
		self::assertSame( 'fallback', $result->unwrapOr( 'fallback' ) );
	}

	/**
	 * Unwrapping a failure is a programming error and must be loud.
	 *
	 * @return void
	 */
	public function test_unwrap_on_failure_throws(): void {
		$threw = false;

		try {
			Result::err( new Failure( 'reputation.timeout' ) )->unwrap();
		} catch ( LogicException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * Maps success values and passes failures through untouched.
	 *
	 * @return void
	 */
	public function test_map_is_success_only(): void {
		self::assertSame( 8, Result::ok( 4 )->map( static fn ( int $value ): int => $value * 2 )->unwrap() );

		$failure = new Failure( 'reputation.disabled' );
		$mapped  = Result::err( $failure )->map( static fn ( int $value ): int => $value * 2 );

		self::assertTrue( $mapped->isErr() );
		self::assertSame( $failure, $mapped->failure() );
	}

	/**
	 * Failure codes are validated, details are optional.
	 *
	 * @return void
	 */
	public function test_failure_validates_code(): void {
		self::assertSame( 'reputation.timeout', ( new Failure( 'reputation.timeout' ) )->code() );
		self::assertSame( 'reputation.timeout: slow', (string) new Failure( 'reputation.timeout', 'slow' ) );

		$threw = false;

		try {
			new Failure( 'Not A Code' );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}
}
