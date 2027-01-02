<?php
/**
 * Property-based tests for score aggregation (docs/TESTING.md T3).
 *
 * @package AntiSpam\Tests\Property
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Property;

use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Invariants that must hold for any sequence of detector weights.
 */
final class ScorePropertyTest extends TestCase {

	use TestTrait;

	/**
	 * Adding a signal never lowers the score, and the score never leaves 0..100.
	 *
	 * @return void
	 */
	public function test_score_is_monotonic_and_bounded(): void {
		$this->forAll( Generators::int(), Generators::int() )->then(
			function ( int $first, int $second ): void {
				$firstWeight  = \abs( $first % 101 );
				$secondWeight = \abs( $second % 101 );
				$key          = DetectorKey::fromString( 'property.detector' );

				$score = Score::zero()->add( new Detection( $key, $firstWeight, Reason::KeywordScore ) );
				$one   = $score->value();
				$two   = $score->add( new Detection( DetectorKey::fromString( 'property.other' ), $secondWeight, Reason::TorExit ) )->value();

				self::assertTrue( $one >= 0 && $one <= Score::MAX );
				self::assertTrue( $two >= $one, 'Score must never decrease when a signal is added.' );
				self::assertTrue( $two <= Score::MAX );
			}
		);
	}

	/**
	 * The same detector can only contribute its strongest signal.
	 *
	 * @return void
	 */
	public function test_duplicate_detector_keeps_maximum(): void {
		$this->forAll( Generators::int(), Generators::int() )->then(
			function ( int $first, int $second ): void {
				$weightA = \abs( $first % 101 );
				$weightB = \abs( $second % 101 );
				$key     = DetectorKey::fromString( 'property.detector' );

				$score = Score::zero()
					->add( new Detection( $key, $weightA, Reason::Honeypot ) )
					->add( new Detection( $key, $weightB, Reason::Honeypot ) );

				self::assertSame( \max( $weightA, $weightB ), $score->value() );
				self::assertCount( $weightA + $weightB > 0 ? 1 : 0, $score->components() );
			}
		);
	}
}
