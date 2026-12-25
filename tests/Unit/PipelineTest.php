<?php
/**
 * Unit tests for the detector pipeline (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\FrozenClock;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Ordering, kind filtering, aggregation and short-circuit behaviour.
 */
final class PipelineTest extends TestCase {

	/**
	 * Detectors run in key order regardless of registration order.
	 *
	 * @return void
	 */
	public function test_detectors_are_ordered_by_key(): void {
		$pipeline = Pipeline::withDetectors(
			array(
				new FixedDetector( DetectorKey::fromString( 'zzz.last' ), 5 ),
				new FixedDetector( DetectorKey::fromString( 'aaa.first' ), 5 ),
			)
		);

		$keys = \array_map(
			static fn ( DetectorKey $key ): string => (string) $key,
			$pipeline->detectorKeys()
		);

		self::assertSame( array( 'aaa.first', 'zzz.last' ), $keys );
	}

	/**
	 * A detector that does not support the kind is never called.
	 *
	 * @return void
	 */
	public function test_unsupported_kind_is_skipped(): void {
		$registrationOnly = new FixedDetector(
			DetectorKey::fromString( 'registration.only' ),
			100,
			Reason::DisposableEmail,
			array( SubmissionKind::Registration )
		);

		$decision = Pipeline::withDetectors( array( $registrationOnly ) )->process( $this->submission( SubmissionKind::Comment ), $this->context() );

		self::assertSame( 0, $registrationOnly->calls );
		self::assertSame( Action::Allow, $decision->action() );
	}

	/**
	 * Scoring stops as soon as blocking is certain.
	 *
	 * @return void
	 */
	public function test_short_circuits_when_blocking(): void {
		$first  = new FixedDetector( DetectorKey::fromString( 'aaa.honeypot' ), 80, Reason::Honeypot );
		$second = new FixedDetector( DetectorKey::fromString( 'zzz.keywords' ), 10, Reason::KeywordScore );

		$decision = Pipeline::withDetectors( array( $second, $first ) )->process( $this->submission(), $this->context() );

		self::assertSame( Action::Block, $decision->action() );
		self::assertSame( 1, $first->calls );
		self::assertSame( 0, $second->calls );
		self::assertTrue( $decision->isBlocking() );
		self::assertSame( array( Reason::Honeypot ), $decision->reasons() );
	}

	/**
	 * Weak signals accumulate into a review decision.
	 *
	 * @return void
	 */
	public function test_accumulates_signals(): void {
		$pipeline = Pipeline::withDetectors(
			array(
				new FixedDetector( DetectorKey::fromString( 'aaa.a' ), 30, Reason::TooFast ),
				new FixedDetector( DetectorKey::fromString( 'bbb.b' ), 25, Reason::KeywordScore ),
			)
		);

		$decision = $pipeline->process( $this->submission(), $this->context() );

		self::assertSame( Action::Review, $decision->action() );
		self::assertSame( 55, $decision->score()->value() );
	}

	/**
	 * An empty pipeline allows everything.
	 *
	 * @return void
	 */
	public function test_empty_pipeline_allows(): void {
		$pipeline = Pipeline::withDetectors( array() );
		$decision = $pipeline->process( $this->submission(), $this->context() );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertCount( 0, $pipeline->detectorKeys() );
	}

	/**
	 * Builds a submission.
	 *
	 * @param SubmissionKind $kind Entry point kind.
	 * @return Submission
	 */
	private function submission( SubmissionKind $kind = SubmissionKind::Comment ): Submission {
		return new Submission(
			SubmissionId::fromString( 'req-1' ),
			$kind,
			IpAddress::fromString( '203.0.113.7' ),
			EmailAddress::fromString( 'user@example.com' ),
			UserAgent::fromString( 'Mozilla/5.0' ),
			Content::fromString( 'hello' ),
			array(),
			new DateTimeImmutable( '2026-01-01T00:00:00+00:00' )
		);
	}

	/**
	 * Builds a context.
	 *
	 * @return Context
	 */
	private function context(): Context {
		return new Context( 'site-hash', false, 'uk', 'req-1', new FrozenClock() );
	}

	/**
	 * A moderator's own submission is allowed even when the evidence would block it (ADR-097).
	 *
	 * @return void
	 */
	public function test_trusted_caller_is_never_blocked(): void {
		$pipeline   = Pipeline::withDetectors(
			array( new FixedDetector( DetectorKey::fromString( 'honeypot.field' ), 100, Reason::Honeypot ) )
		);
		$submission = $this->submission();

		$blocked = $pipeline->process( $submission, $this->context() );
		$trusted = $pipeline->process( $submission, $this->context()->withCanModerate( true ) );

		self::assertSame( Action::Block, $blocked->action() );
		self::assertSame( Action::Allow, $trusted->action() );
		self::assertSame( 100, $trusted->score()->value() );
		self::assertContains( Reason::TrustedUser, $trusted->reasons() );
	}
}
