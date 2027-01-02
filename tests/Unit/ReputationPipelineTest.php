<?php
/**
 * Unit tests for the reputation decorator (ADR-004, ADR-270).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\ReputationRecord;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Engine\ReputationPipeline;
use AntiSpam\Core\Support\Result;
use AntiSpam\Tests\Support\CountingReputationProvider;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\SubmissionBuilder;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The provider is asked only about a verdict it can still change, and a failed lookup is
 * recorded as degradation rather than silently swallowed.
 */
final class ReputationPipelineTest extends TestCase {

	/**
	 * R-1: an allowed submission never reaches the provider.
	 *
	 * @return void
	 */
	public function test_allow_does_not_call_the_provider(): void {
		$provider = $this->provider( $this->spam( 90 ) );

		$decision = $this->pipeline( $provider )->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( 0, $provider->calls );
		self::assertSame( Action::Allow, $decision->action() );
		self::assertSame( array(), $decision->reasons() );
	}

	/**
	 * R-2: a blocked submission short-circuits inside the scoring pipeline, so no lookup either.
	 *
	 * @return void
	 */
	public function test_block_does_not_call_the_provider(): void {
		$provider = $this->provider( $this->spam( 90 ) );

		$decision = $this->pipeline( $provider, 80 )->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( 0, $provider->calls );
		self::assertSame( Action::Block, $decision->action() );
	}

	/**
	 * R-3: a positive verdict adds the reputation reason and raises the action, capped so one
	 * remote signal cannot be the whole case on its own.
	 *
	 * @return void
	 */
	public function test_a_spam_record_raises_the_action(): void {
		$provider = $this->provider( $this->spam( 100 ) );
		$decision = $this->pipeline( $provider, 50 )->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( 1, $provider->calls );
		self::assertContains( Reason::Reputation, $decision->reasons() );
		self::assertSame( 50 + ReputationPipeline::WEIGHT_CAP, $decision->score()->value() );
		self::assertSame( Action::Block, $decision->action() );
	}

	/**
	 * R-4: a clean record leaves the decision exactly as the thresholds made it.
	 *
	 * @return void
	 */
	public function test_a_clean_record_changes_nothing(): void {
		$decision = $this->pipeline( $this->provider( $this->clean() ), 50 )
			->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( Action::Review, $decision->action() );
		self::assertNotContains( Reason::Reputation, $decision->reasons() );
		self::assertSame( 50, $decision->score()->value() );
	}

	/**
	 * R-5: fail-open lets the submission through and says why the upstream was not consulted.
	 *
	 * @return void
	 */
	public function test_failure_with_fail_open_allows_and_records_degradation(): void {
		$decision = $this->pipeline( $this->provider( $this->down() ), 50, FailMode::FailOpen )
			->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertContains( Reason::ProviderDegraded, $decision->reasons() );
		self::assertSame( 50, $decision->score()->value(), 'the evidence stays in the log' );
	}

	/**
	 * R-6: fail-closed holds the submission for review instead of guessing.
	 *
	 * @return void
	 */
	public function test_failure_with_fail_closed_holds_for_review(): void {
		$decision = $this->pipeline( $this->provider( $this->down() ), 50, FailMode::FailClosed )
			->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( Action::Review, $decision->action() );
		self::assertContains( Reason::ProviderDegraded, $decision->reasons() );
	}

	/**
	 * R-7: no key configured is not an outage.
	 *
	 * @return void
	 */
	public function test_not_configured_is_not_degradation(): void {
		$provider = $this->provider( Result::err( new Failure( ReputationPipeline::NOT_CONFIGURED ) ) );
		$decision = $this->pipeline( $provider, 50 )->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( 1, $provider->calls );
		self::assertSame( Action::Review, $decision->action() );
		self::assertNotContains( Reason::ProviderDegraded, $decision->reasons() );
	}

	/**
	 * R-8: without a client address there is nothing to look up.
	 *
	 * @return void
	 */
	public function test_missing_ip_skips_the_lookup(): void {
		$provider = $this->provider( $this->down() );
		$decision = $this->pipeline( $provider, 50 )->process(
			SubmissionBuilder::comment()->withoutIp()->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( 0, $provider->calls );
		self::assertSame( Action::Review, $decision->action() );
		self::assertNotContains( Reason::ProviderDegraded, $decision->reasons() );
	}

	/**
	 * R-9: a moderator's submission is already allowed by the inner pipeline (ADR-097), so the
	 * decorator never even asks the upstream about it.
	 *
	 * @return void
	 */
	public function test_moderator_never_reaches_the_provider(): void {
		$provider = $this->provider( $this->down() );
		$context  = SubmissionBuilder::context()->withCanModerate( true );
		$decision = $this->pipeline( $provider, 50, FailMode::FailClosed )
			->process( SubmissionBuilder::comment()->build(), $context );

		self::assertSame( 0, $provider->calls );
		self::assertSame( Action::Allow, $decision->action() );
		self::assertContains( Reason::TrustedUser, $decision->reasons() );
		self::assertNotContains( Reason::ProviderDegraded, $decision->reasons() );
	}

	/**
	 * R-9b: if the inner pipeline hands back a hold for a moderator anyway, the decorator's own
	 * degradation does not escalate it.
	 *
	 * @return void
	 */
	public function test_degradation_never_holds_a_moderator(): void {
		$inner = new class() implements \AntiSpam\Core\Contract\PipelineInterface {
			/**
			 * Ignores the context on purpose: the decorator has to coerce the hold itself.
			 *
			 * @param \AntiSpam\Core\Domain\Submission $submission Submission.
			 * @param \AntiSpam\Core\Domain\Context    $context Context.
			 * @return \AntiSpam\Core\Domain\Decision
			 */
			public function process(
				\AntiSpam\Core\Domain\Submission $submission,
				\AntiSpam\Core\Domain\Context $context
			): \AntiSpam\Core\Domain\Decision {
				unset( $submission, $context );

				return \AntiSpam\Core\Domain\Decision::of(
					Action::Review,
					\AntiSpam\Core\Domain\Score::zero()->add(
						new \AntiSpam\Core\Domain\Detection(
							DetectorKey::fromString( 'test.signal' ),
							50,
							Reason::KeywordScore
						)
					)
				);
			}

			/**
			 * No detectors behind this stub.
			 *
			 * @return list<DetectorKey>
			 */
			public function detectorKeys(): array {
				return array();
			}
		};

		$context  = SubmissionBuilder::context()->withCanModerate( true );
		$pipeline = new ReputationPipeline( $inner, $this->provider( $this->down() ), DecisionPolicy::defaults(), FailMode::FailClosed );
		$decision = $pipeline->process( SubmissionBuilder::comment()->build(), $context );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertContains( Reason::TrustedUser, $decision->reasons(), 'the hold was coerced, not hidden (ADR-097)' );
		self::assertContains( Reason::ProviderDegraded, $decision->reasons() );
	}

	/**
	 * R-10: dry run keeps the evidence and the wanted action, and still allows (ADR-098).
	 *
	 * @return void
	 */
	public function test_dry_run_softens_a_positive_verdict(): void {
		$pipeline = new ReputationPipeline(
			$this->scoring( 50 ),
			$this->provider( $this->spam( 100 ) ),
			new DecisionPolicy( 70, 50, 35, true )
		);

		$decision = $pipeline->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertSame( Action::Block, $decision->would() );
		self::assertContains( Reason::Reputation, $decision->reasons() );
	}

	/**
	 * R-10b: dry run must not turn a degraded lookup into a hold either.
	 *
	 * @return void
	 */
	public function test_dry_run_softens_a_degraded_hold(): void {
		$pipeline = new ReputationPipeline(
			$this->scoring( 50 ),
			$this->provider( $this->down() ),
			new DecisionPolicy( 70, 50, 35, true ),
			FailMode::FailClosed
		);

		$decision = $pipeline->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertSame( Action::Review, $decision->would() );
		self::assertContains( Reason::ProviderDegraded, $decision->reasons() );
	}

	/**
	 * R-11: repeated notes do not duplicate the reason.
	 *
	 * @return void
	 */
	public function test_degradation_reason_is_not_duplicated(): void {
		$pipeline = new ReputationPipeline(
			$this->scoring( 50 ),
			$this->provider( $this->down() ),
			DecisionPolicy::defaults(),
			FailMode::FailOpen
		);

		$decision = $pipeline->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( 1, \count( \array_keys( $decision->reasons(), Reason::ProviderDegraded, true ) ) );
	}

	/**
	 * Detector keys stay the inner pipeline's: this decorator is not a detector.
	 *
	 * @return void
	 */
	public function test_detector_keys_are_delegated(): void {
		$keys = $this->pipeline( $this->provider( $this->clean() ) )->detectorKeys();

		self::assertSame( array( 'test.signal' ), \array_map( 'strval', $keys ) );
	}

	/**
	 * Builds a scoring pipeline that reports one preset weight.
	 *
	 * @param int $weight Weight of the fixed detector.
	 * @return Pipeline
	 */
	private function scoring( int $weight ): Pipeline {
		return Pipeline::withDetectors(
			array( new FixedDetector( DetectorKey::fromString( 'test.signal' ), $weight ) )
		);
	}

	/**
	 * Wraps the scoring pipeline in the decorator under test.
	 *
	 * @param CountingReputationProvider $provider Provider double.
	 * @param int                        $weight Local score.
	 * @param FailMode                   $failMode Degradation policy.
	 * @return ReputationPipeline
	 */
	private function pipeline(
		CountingReputationProvider $provider,
		int $weight = 0,
		FailMode $failMode = FailMode::FailOpen
	): ReputationPipeline {
		return new ReputationPipeline( $this->scoring( $weight ), $provider, DecisionPolicy::defaults(), $failMode );
	}

	/**
	 * Provider double returning a preset result.
	 *
	 * @param Result<\AntiSpam\Core\Domain\ReputationRecord> $result Result.
	 * @return CountingReputationProvider
	 */
	private function provider( Result $result ): CountingReputationProvider {
		return new CountingReputationProvider( $result );
	}

	/**
	 * A known-bad record.
	 *
	 * @param int $confidence Confidence 0..100.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 */
	private function spam( int $confidence ): Result {
		return Result::ok( new ReputationRecord( true, $confidence, 'stub', new DateTimeImmutable( '2026-01-01T00:00:00+00:00' ) ) );
	}

	/**
	 * A record that knows nothing.
	 *
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 */
	private function clean(): Result {
		return Result::ok( new ReputationRecord( false, 0, 'stub', new DateTimeImmutable( '2026-01-01T00:00:00+00:00' ) ) );
	}

	/**
	 * A failed lookup.
	 *
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord>
	 */
	private function down(): Result {
		return Result::err( new Failure( 'reputation.timeout' ) );
	}
}
