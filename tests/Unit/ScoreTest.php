<?php
/**
 * Unit tests for Score aggregation (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use PHPUnit\Framework\TestCase;

/**
 * Additivity, idempotence per detector, ceiling and reason ordering.
 */
final class ScoreTest extends TestCase {

	/**
	 * Empty score.
	 *
	 * @return void
	 */
	public function test_zero_score(): void {
		$score = Score::zero();

		self::assertSame( 0, $score->value() );
		self::assertCount( 0, $score->components() );
		self::assertCount( 0, $score->reasons() );
	}

	/**
	 * Signals add up and the original score stays untouched (immutability).
	 *
	 * @return void
	 */
	public function test_adds_signals_without_mutating(): void {
		$zero  = Score::zero();
		$first = $zero->add( new Detection( DetectorKey::fromString( 'honeypot' ), 40, Reason::Honeypot ) );
		$both  = $first->add( new Detection( DetectorKey::fromString( 'rate' ), 25, Reason::RateLimited ) );

		self::assertSame( 0, $zero->value() );
		self::assertSame( 40, $first->value() );
		self::assertSame( 65, $both->value() );
	}

	/**
	 * Zero-weight detections never change the score.
	 *
	 * @return void
	 */
	public function test_ignores_zero_weight(): void {
		$key   = DetectorKey::fromString( 'honeypot' );
		$score = Score::zero()->add( Detection::none( $key ) );

		self::assertSame( 0, $score->value() );
		self::assertCount( 0, $score->components() );
	}

	/**
	 * One detector can only contribute its strongest signal (no double counting).
	 *
	 * @return void
	 */
	public function test_keeps_strongest_signal_per_detector(): void {
		$key   = DetectorKey::fromString( 'keywords' );
		$score = Score::zero()
			->add( new Detection( $key, 30, Reason::KeywordScore ) )
			->add( new Detection( $key, 20, Reason::KeywordScore ) );

		self::assertSame( 30, $score->value() );
		self::assertCount( 1, $score->components() );
	}

	/**
	 * The score is capped at 100.
	 *
	 * @return void
	 */
	public function test_caps_at_max(): void {
		$score = Score::zero()
			->add( new Detection( DetectorKey::fromString( 'a1' ), 100, Reason::Honeypot ) )
			->add( new Detection( DetectorKey::fromString( 'b2' ), 100, Reason::TorExit ) );

		self::assertSame( Score::MAX, $score->value() );
	}

	/**
	 * Strongest reason comes first, duplicates collapse.
	 *
	 * @return void
	 */
	public function test_reasons_are_ordered_and_unique(): void {
		$score = Score::zero()
			->add( new Detection( DetectorKey::fromString( 'weak' ), 10, Reason::KeywordScore ) )
			->add( new Detection( DetectorKey::fromString( 'strong' ), 80, Reason::Honeypot ) );

		self::assertSame( array( Reason::Honeypot, Reason::KeywordScore ), $score->reasons() );
		self::assertTrue( $score->isAtLeast( 90 ) );
		self::assertFalse( $score->isAtLeast( 91 ) );
	}

	/**
	 * A note adds a reason without adding suspicion, survives later detections and never duplicates.
	 *
	 * @return void
	 */
	public function test_note_adds_reason_without_weight(): void {
		$score = Score::zero()
			->add( new Detection( DetectorKey::fromString( 'hp' ), 70, Reason::Honeypot ) )
			->note( Reason::TrustedUser );

		self::assertSame( 70, $score->value() );
		self::assertSame( array( Reason::Honeypot, Reason::TrustedUser ), $score->reasons() );

		$extended = $score
			->add( new Detection( DetectorKey::fromString( 'tor' ), 20, Reason::TorExit ) )
			->note( Reason::TrustedUser );

		self::assertSame( 90, $extended->value() );
		self::assertSame(
			1,
			\count(
				\array_filter(
					$extended->reasons(),
					static fn( Reason $reason ): bool => Reason::TrustedUser === $reason
				)
			)
		);
	}
}
