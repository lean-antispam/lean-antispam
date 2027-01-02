<?php
/**
 * ADR-244 — the narrow rule that publishes a known author's comment without a moderator.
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
use AntiSpam\Core\Engine\AutoApproval;
use PHPUnit\Framework\TestCase;

/**
 * Every condition is checked on its own: one strong signal, one point over the ceiling, one approval
 * short, or dry run — each is enough to send the comment back to the ordinary queue.
 */
final class AutoApprovalTest extends TestCase {

	/**
	 * The clean case: an allow, a low score, an author with history.
	 *
	 * @return void
	 */
	public function test_a_known_author_with_a_clean_score_is_approved(): void {
		$rule = new AutoApproval();

		self::assertTrue( $rule->accepts( Decision::of( Action::Allow, Score::zero() ), AutoApproval::MIN_APPROVALS ) );
	}

	/**
	 * A first-time author and one who was approved only once both stay in the queue.
	 *
	 * @return void
	 */
	public function test_too_little_history_is_not_enough(): void {
		$rule = new AutoApproval();

		self::assertFalse( $rule->accepts( Decision::of( Action::Allow, Score::zero() ), 0 ) );
		self::assertFalse( $rule->accepts( Decision::of( Action::Allow, Score::zero() ), AutoApproval::MIN_APPROVALS - 1 ) );
	}

	/**
	 * A score above the ceiling is a decision somebody already found suspicious.
	 *
	 * @return void
	 */
	public function test_the_score_ceiling_holds(): void {
		$rule = new AutoApproval();

		self::assertTrue( $rule->eligible( Decision::of( Action::Allow, $this->score( AutoApproval::MAX_SCORE ) ) ) );
		self::assertFalse( $rule->eligible( Decision::of( Action::Allow, $this->score( AutoApproval::MAX_SCORE + 1 ) ) ) );
	}

	/**
	 * Each strong signal vetoes the rule on its own, whatever the total says.
	 *
	 * @return void
	 */
	public function test_every_strong_signal_vetoes_the_rule(): void {
		$rule = new AutoApproval();

		foreach ( array( Reason::Honeypot, Reason::TooFast, Reason::DisposableEmail, Reason::TorExit, Reason::EarlyListed ) as $reason ) {
			$decision = Decision::of( Action::Allow, Score::zero()->note( $reason ) );

			self::assertFalse( $rule->eligible( $decision ), $reason->value . ' must veto the rule' );
		}
	}

	/**
	 * A weak note is not a veto: only the listed signals are.
	 *
	 * @return void
	 */
	public function test_a_weak_note_does_not_veto(): void {
		$rule = new AutoApproval();

		self::assertTrue( $rule->eligible( Decision::of( Action::Allow, Score::zero()->note( Reason::KeywordScore ) ) ) );
	}

	/**
	 * Anything but an allow is never upgraded, and dry run never publishes.
	 *
	 * @return void
	 */
	public function test_only_allow_and_never_under_dry_run(): void {
		$rule = new AutoApproval();

		self::assertFalse( $rule->eligible( Decision::of( Action::Review, Score::zero() ) ) );
		self::assertFalse( $rule->eligible( Decision::of( Action::Block, Score::zero() ) ) );

		// What thresholds wanted, downgraded for observation: still not ours to publish.
		self::assertFalse( $rule->eligible( new Decision( Action::Allow, Score::zero(), Action::Review ) ) );

		$observing = new AutoApproval( true );

		self::assertFalse( $observing->eligible( Decision::of( Action::Allow, Score::zero() ) ) );
		self::assertFalse( $observing->accepts( Decision::of( Action::Allow, Score::zero() ), 5 ) );
	}

	/**
	 * Score carrying one weighted detection.
	 *
	 * @param int $weight Weight.
	 * @return Score
	 */
	private function score( int $weight ): Score {
		return Score::zero()->add(
			new Detection( DetectorKey::fromString( 'test.fixed' ), $weight, Reason::KeywordScore )
		);
	}
}
