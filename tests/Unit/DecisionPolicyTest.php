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
}
