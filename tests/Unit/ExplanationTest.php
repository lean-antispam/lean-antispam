<?php
/**
 * "Why was this blocked?" answered from the decision itself (ADR-098, P7.1).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Support\DecisionExplainer;
use PHPUnit\Framework\TestCase;

/**
 * The explanation is arithmetic over stored evidence — the same numbers the engine used, no guessing.
 */
final class ExplanationTest extends TestCase {

	/**
	 * Contributions, total, thresholds and the distance to the next action.
	 *
	 * @return void
	 */
	public function test_explains_contributions_and_distance(): void {
		$score = Score::zero()
			->add( new Detection( DetectorKey::fromString( 'honeypot.field' ), 85, Reason::Honeypot ) )
			->add( new Detection( DetectorKey::fromString( 'email.disposable' ), 55, Reason::DisposableEmail ) );

		$decision  = ( new DecisionPolicy( 70, 50, 35 ) )->decide( $score );
		$explained = ( new DecisionExplainer( DecisionPolicy::defaults() ) )->explain( $decision );

		self::assertSame( 100, $explained->total() );
		self::assertSame( Action::Block, $explained->action() );
		self::assertNull( $explained->would() );
		self::assertSame( 30, $explained->distanceTo( Action::Block ) ?? 0 );
		self::assertSame(
			array(
				array(
					'key'    => 'honeypot.field',
					'weight' => 85,
					'reason' => 'honeypot',
				),
				array(
					'key'    => 'email.disposable',
					'weight' => 55,
					'reason' => 'disposable_email',
				),
			),
			$explained->components()
		);
		self::assertSame(
			array(
				'challenge' => 35,
				'review'    => 50,
				'block'     => 70,
			),
			$explained->thresholds()
		);
	}

	/**
	 * A submission that was eight points short says so, in the direction a human reads it.
	 *
	 * @return void
	 */
	public function test_distance_is_signed_and_allow_has_no_threshold(): void {
		$decision  = ( new DecisionPolicy( 70, 50, 35 ) )->decide( $this->score( 62 ) );
		$explained = ( new DecisionExplainer( DecisionPolicy::defaults() ) )->explain( $decision );

		self::assertSame( Action::Review, $explained->action() );
		self::assertSame( -8, $explained->distanceTo( Action::Block ) );
		self::assertSame( 12, $explained->distanceTo( Action::Review ) );
		self::assertNull( $explained->distanceTo( Action::Allow ) );
	}

	/**
	 * A dry-run decision explains both answers.
	 *
	 * @return void
	 */
	public function test_explains_what_dry_run_would_have_done(): void {
		$policy    = new DecisionPolicy( 70, 50, 35, true );
		$explained = ( new DecisionExplainer( $policy ) )->explain( $policy->decide( $this->score( 72 ) ) );

		self::assertSame( Action::Allow, $explained->action() );
		self::assertSame( Action::Block, $explained->would() );
		self::assertStringContainsString( 'would=block', $explained->describe() );
		self::assertStringContainsString( 'block=70 review=50 challenge=35', $explained->describe() );
	}

	/**
	 * One line per decision, carrying codes only — safe to log and to print in a terminal.
	 *
	 * @return void
	 */
	public function test_describe_is_a_single_line_without_pii(): void {
		$decision  = Decision::of( Action::Allow, Score::zero() );
		$explained = ( new DecisionExplainer( DecisionPolicy::defaults() ) )->explain( $decision );

		self::assertSame(
			'action=allow score=0 of block=70 review=50 challenge=35 [-]',
			$explained->describe()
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
