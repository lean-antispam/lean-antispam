<?php
/**
 * Unit tests for DecisionPolicy thresholds (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Engine\DecisionPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Threshold mapping and configuration validation.
 */
final class DecisionPolicyTest extends TestCase {

	/**
	 * Defaults map scores onto the four actions.
	 *
	 * @return void
	 */
	public function test_default_thresholds_map_actions(): void {
		$policy = DecisionPolicy::defaults();

		self::assertSame( Action::Allow, $policy->decide( $this->score( 0 ) )->action() );
		self::assertSame( Action::Challenge, $policy->decide( $this->score( 35 ) )->action() );
		self::assertSame( Action::Review, $policy->decide( $this->score( 50 ) )->action() );
		self::assertSame( Action::Block, $policy->decide( $this->score( 70 ) )->action() );
		self::assertSame( Action::Block, $policy->decide( $this->score( 100 ) )->action() );
	}

	/**
	 * Action severity is monotonic in the score.
	 *
	 * @return void
	 */
	public function test_severity_is_monotonic(): void {
		$policy   = DecisionPolicy::defaults();
		$previous = -1;

		foreach ( array( 0, 10, 34, 35, 49, 50, 69, 70, 100 ) as $value ) {
			$severity = $policy->decide( $this->score( $value ) )->action()->severity();

			self::assertTrue( $severity >= $previous, 'Severity must never decrease with a higher score.' );
			$previous = $severity;
		}
	}

	/**
	 * Misordered thresholds are rejected at construction.
	 *
	 * @return void
	 */
	public function test_rejects_misordered_thresholds(): void {
		$threw = false;

		try {
			new DecisionPolicy( 40, 60, 20 );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * Degradation follows the configured fail mode (ADR-010).
	 *
	 * @return void
	 */
	public function test_degraded_action_follows_fail_mode(): void {
		$policy = DecisionPolicy::defaults();

		self::assertSame( Action::Allow, $policy->degraded( FailMode::FailOpen ) );
		self::assertSame( Action::Review, $policy->degraded( FailMode::FailClosed ) );
	}

	/**
	 * Score with one detection of the given weight.
	 *
	 * @param int $weight Weight 0..100.
	 * @return Score
	 */
	private function score( int $weight ): Score {
		if ( 0 === $weight ) {
			return Score::zero();
		}

		return Score::zero()->add( new Detection( DetectorKey::fromString( 'test' ), $weight, Reason::KeywordScore ) );
	}

	/**
	 * A trusted caller is never blocked, reviewed or challenged — but the score stays (ADR-097).
	 *
	 * @return void
	 */
	public function test_trusted_caller_is_allowed_with_a_note(): void {
		$policy = DecisionPolicy::defaults();

		foreach ( array( 70, 85, 100 ) as $weight ) {
			$decision = $policy->trusted( $policy->decide( $this->score( $weight ) ) );

			self::assertSame( Action::Allow, $decision->action() );
			self::assertSame( $weight, $decision->score()->value() );
			self::assertContains( Reason::TrustedUser, $decision->reasons() );
		}
	}

	/**
	 * An already-allowed submission gains no note: nothing was overridden.
	 *
	 * @return void
	 */
	public function test_trusted_caller_keeps_a_clean_allow(): void {
		$policy = DecisionPolicy::defaults();
		$plain  = $policy->decide( $this->score( 10 ) );

		self::assertSame( $plain, $policy->trusted( $plain ) );
		self::assertNotContains( Reason::TrustedUser, $plain->reasons() );
	}

	/**
	 * Dry run is off by default, and a three-argument policy still blocks.
	 *
	 * @return void
	 */
	public function test_dry_run_is_off_by_default(): void {
		$policy = new DecisionPolicy( 70, 50, 35 );

		self::assertFalse( $policy->isDryRun() );
		self::assertSame( Action::Block, $policy->decide( $this->score( 90 ) )->action() );
		self::assertSame( 70, $policy->blockThreshold() );
		self::assertSame(
			array(
				'challenge' => 35,
				'review'    => 50,
				'block'     => 70,
			),
			$policy->thresholds()
		);
	}

	/**
	 * Dry run downgrades the action and remembers what the thresholds wanted (ADR-098).
	 *
	 * @return void
	 */
	public function test_dry_run_keeps_the_would_be_action(): void {
		$policy   = new DecisionPolicy( 70, 50, 35, true );
		$decision = $policy->decide( $this->score( 90 ) );

		self::assertTrue( $policy->isDryRun() );
		self::assertSame( Action::Allow, $decision->action() );
		self::assertSame( Action::Block, $decision->would() );
		self::assertSame( 90, $decision->score()->value() );
	}

	/**
	 * Trust beats observation: a moderator's own dry-run decision loses its would-be action.
	 *
	 * @return void
	 */
	public function test_trusted_drops_the_dry_run_intent(): void {
		$policy  = new DecisionPolicy( 70, 50, 35, true );
		$plain   = $policy->decide( $this->score( 90 ) );
		$trusted = $policy->trusted( $plain );

		self::assertSame( Action::Allow, $trusted->action() );
		self::assertNull( $trusted->would() );
		self::assertContains( Reason::TrustedUser, $trusted->reasons() );
	}

	/**
	 * Boundaries: thresholds at exactly 0 and 100 are valid; anything outside or misordered throws.
	 *
	 * @return void
	 */
	public function test_threshold_bounds_and_ordering_are_enforced(): void {
		// Exactly at the edge is legal.
		foreach ( array( array( 100, 100, 100 ), array( 0, 0, 0 ), array( 70, 70, 70 ), array( 70, 50, 50 ) ) as $triple ) {
			$policy = new DecisionPolicy( $triple[0], $triple[1], $triple[2] );
			self::assertSame( $triple[0], $policy->blockThreshold() );
		}

		$invalid = array(
			array( 101, 50, 10 ),   // block above the scale.
			array( 101, 101, 101 ), // ordered, but above the scale.
			array( 100, 101, 10 ),  // review above block.
			array( 50, 50, 101 ),   // challenge above the scale.
			array( 50, 50, -1 ),    // challenge below zero.
			array( 50, 51, 10 ),    // review above block.
			array( 50, 50, 51 ),    // challenge above review.
			array( -1, -1, -1 ),    // negative thresholds.
		);

		foreach ( $invalid as $triple ) {
			$threw = false;

			try {
				new DecisionPolicy( $triple[0], $triple[1], $triple[2] );
			} catch ( InvalidArgumentException $exception ) {
				$threw = true;
			}

			self::assertTrue( $threw, implode( '/', $triple ) . ' must be refused' );
		}
	}

	/**
	 * Every action band is inclusive at its lower edge, just below it falls back one tier.
	 *
	 * @return void
	 */
	public function test_action_bands_are_inclusive_at_the_lower_edge(): void {
		$policy = DecisionPolicy::defaults();

		self::assertSame( Action::Allow, $policy->decide( $this->score( 34 ) )->action() );
		self::assertSame( Action::Challenge, $policy->decide( $this->score( 35 ) )->action() );
		self::assertSame( Action::Challenge, $policy->decide( $this->score( 49 ) )->action() );
		self::assertSame( Action::Review, $policy->decide( $this->score( 50 ) )->action() );
		self::assertSame( Action::Review, $policy->decide( $this->score( 69 ) )->action() );
		self::assertSame( Action::Block, $policy->decide( $this->score( 70 ) )->action() );
	}
}
