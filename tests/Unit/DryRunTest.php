<?php
/**
 * Dry run: observe instead of acting (ADR-098, P7.1).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Engine\DecisionPolicy;
use PHPUnit\Framework\TestCase;

/**
 * The mode exists so an owner can see what the plugin would do before letting it act. The contract
 * that matters: nothing is blocked, the evidence is untouched, and what was wanted is preserved.
 */
final class DryRunTest extends TestCase {

	/**
	 * Every non-allow action degrades to allow, and remembers what it wanted to be.
	 *
	 * @return void
	 */
	public function test_dry_run_allows_everything_but_keeps_the_intent(): void {
		$policy = new DecisionPolicy( 70, 50, 35, true );

		self::assertTrue( $policy->isDryRun() );

		foreach ( array(
			35 => Action::Challenge,
			50 => Action::Review,
			70 => Action::Block,
		) as $value => $wanted ) {
			$decision = $policy->decide( $this->score( $value ) );

			self::assertSame( Action::Allow, $decision->action() );
			self::assertSame( $wanted, $decision->would() );
			self::assertSame( $value, $decision->score()->value() );
			self::assertFalse( $decision->isBlocking() );
		}
	}

	/**
	 * A clean submission carries no intent to override.
	 *
	 * @return void
	 */
	public function test_dry_run_leaves_a_clean_submission_alone(): void {
		$decision = ( new DecisionPolicy( 70, 50, 35, true ) )->decide( $this->score( 10 ) );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertNull( $decision->would() );
	}

	/**
	 * Off by default: a fresh install protects rather than watches.
	 *
	 * @return void
	 */
	public function test_production_defaults_are_not_dry_run(): void {
		$policy = DecisionPolicy::defaults();

		self::assertFalse( $policy->isDryRun() );
		self::assertSame( Action::Block, $policy->decide( $this->score( 70 ) )->action() );
		self::assertNull( $policy->decide( $this->score( 70 ) )->would() );
	}

	/**
	 * Trust wins over observation: a moderator's own submission has no "would have been" either.
	 *
	 * @return void
	 */
	public function test_trust_wins_over_dry_run(): void {
		$policy   = new DecisionPolicy( 70, 50, 35, true );
		$decision = $policy->trusted( $policy->decide( $this->score( 90 ) ) );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertNull( $decision->would() );
		self::assertContains( Reason::TrustedUser, $decision->reasons() );
	}

	/**
	 * The log line says both things, so a dry-run row is not mistaken for a clean one.
	 *
	 * @return void
	 */
	public function test_describe_reports_the_intent(): void {
		$decision = ( new DecisionPolicy( 70, 50, 35, true ) )->decide( $this->score( 80 ) );

		self::assertStringContainsString( 'action=allow', $decision->describe() );
		self::assertStringContainsString( 'would=block', $decision->describe() );
	}

	/**
	 * Thresholds are readable, because the explainer needs them without re-asking the settings.
	 *
	 * @return void
	 */
	public function test_thresholds_are_exposed(): void {
		self::assertSame(
			array(
				'challenge' => 35,
				'review'    => 50,
				'block'     => 70,
			),
			DecisionPolicy::defaults()->thresholds()
		);
	}

	/**
	 * A score with one signal of the given weight.
	 *
	 * @param int $weight Weight.
	 * @return Score
	 */
	private function score( int $weight ): Score {
		return Score::zero()->add( new Detection( DetectorKey::fromString( 'test.signal' ), $weight, Reason::Honeypot ) );
	}
}
