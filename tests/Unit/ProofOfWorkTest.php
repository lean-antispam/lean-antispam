<?php
/**
 * ADR-079 — the puzzle itself: leading zero bits, and a counter that actually solves one.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Support\ProofOfWork;
use PHPUnit\Framework\TestCase;

/**
 * Pure maths, so no WordPress and no doubles.
 */
final class ProofOfWorkTest extends TestCase {

	/**
	 * The run of zero bits is counted byte by byte, then bit by bit.
	 *
	 * @return void
	 */
	public function test_leading_zero_bits_are_counted_correctly(): void {
		self::assertSame( 0, ProofOfWork::leadingZeroBits( 'ff' ) );
		self::assertSame( 0, ProofOfWork::leadingZeroBits( '80' ) );
		self::assertSame( 1, ProofOfWork::leadingZeroBits( '40' ) );
		self::assertSame( 4, ProofOfWork::leadingZeroBits( '08' ) );
		self::assertSame( 8, ProofOfWork::leadingZeroBits( '00ff' ) );
		self::assertSame( 16, ProofOfWork::leadingZeroBits( '0000ff' ) );
		self::assertSame( 12, ProofOfWork::leadingZeroBits( '000f' ) );
	}

	/**
	 * A counter found by the solver verifies, and the counter before it does not have to.
	 *
	 * @return void
	 */
	public function test_a_solved_counter_verifies(): void {
		$seed    = 'seed-for-the-test';
		$counter = ProofOfWork::solve( $seed, ProofOfWork::MIN_DIFFICULTY );

		self::assertNotNull( $counter, 'a difficulty of 8 bits must be reachable' );
		self::assertTrue( ProofOfWork::matches( $seed, $counter, ProofOfWork::MIN_DIFFICULTY ) );
		self::assertFalse( ProofOfWork::matches( 'another-seed', $counter, ProofOfWork::MIN_DIFFICULTY ), 'a counter only solves its own seed' );
	}

	/**
	 * Nonsense input is refused before any hashing.
	 *
	 * @return void
	 */
	public function test_malformed_counters_and_difficulties_are_refused(): void {
		self::assertFalse( ProofOfWork::matches( 'seed', '', 8 ) );
		self::assertFalse( ProofOfWork::matches( '', '1', 8 ) );
		self::assertFalse( ProofOfWork::matches( 'seed', 'abc', 8 ), 'the counter is a number' );
		self::assertFalse( ProofOfWork::matches( 'seed', '1', ProofOfWork::MIN_DIFFICULTY - 1 ) );
		self::assertFalse( ProofOfWork::matches( 'seed', '1', ProofOfWork::MAX_DIFFICULTY + 1 ) );
	}

	/**
	 * The plugin refuses to ask for a difficulty it did not agree to.
	 *
	 * @return void
	 */
	public function test_difficulty_bounds(): void {
		self::assertTrue( ProofOfWork::isDifficulty( ProofOfWork::MIN_DIFFICULTY ) );
		self::assertTrue( ProofOfWork::isDifficulty( ProofOfWork::MAX_DIFFICULTY ) );
		self::assertFalse( ProofOfWork::isDifficulty( 0 ) );
		self::assertFalse( ProofOfWork::isDifficulty( ProofOfWork::MAX_DIFFICULTY + 1 ) );
	}
}
