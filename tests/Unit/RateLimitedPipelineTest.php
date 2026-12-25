<?php
/**
 * Unit tests for the throttling pipeline decorator (docs/TESTING.md T2, T8.14).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Engine\RateLimitedPipeline;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\FixedRateLimiter;
use AntiSpam\Tests\Support\SubmissionBuilder;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * The gate must run before detectors and must not depend on anything the client controls.
 */
final class RateLimitedPipelineTest extends TestCase {

	/**
	 * An allowed request reaches the detectors.
	 *
	 * @return void
	 */
	public function test_allowed_requests_reach_detectors(): void {
		$limiter  = new FixedRateLimiter( RateLimitResult::allowed( 4 ) );
		$pipeline = new RateLimitedPipeline(
			Pipeline::withDetectors( array( new FixedDetector( DetectorKey::fromString( 'aaa.probe' ), 80, Reason::Honeypot ) ) ),
			$limiter
		);

		$decision = $pipeline->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( Action::Block, $decision->action() );
		self::assertCount( 1, $limiter->consumed );
		self::assertStringContainsString( 'comment', $limiter->consumed[0] );
	}

	/**
	 * A denied request is blocked by the gate alone, before any detector runs.
	 *
	 * @return void
	 */
	public function test_denied_requests_are_blocked_before_detectors(): void {
		$probe    = new FixedDetector( DetectorKey::fromString( 'aaa.probe' ), 80, Reason::Honeypot );
		$pipeline = new RateLimitedPipeline(
			Pipeline::withDetectors( array( $probe ) ),
			new FixedRateLimiter( RateLimitResult::denied( 120 ) ),
			new RateLimitPolicy( 5, 600 )
		);

		$decision = $pipeline->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( Action::Block, $decision->action() );
		self::assertSame( array( Reason::RateLimited ), $decision->reasons() );
		self::assertSame( 0, $probe->calls );
		self::assertSame( '120', $decision->score()->components()[0]->evidence()['retry_after'] );
	}

	/**
	 * Submissions without a client address are passed through (API calls may have none).
	 *
	 * @return void
	 */
	public function test_requests_without_ip_are_passed_through(): void {
		$limiter  = new FixedRateLimiter( RateLimitResult::denied( 60 ) );
		$pipeline = new RateLimitedPipeline( Pipeline::withDetectors( array() ), $limiter );

		$submission = new Submission(
			SubmissionId::fromString( 'api-1' ),
			SubmissionKind::Api,
			null,
			null,
			UserAgent::fromString( '' ),
			Content::empty(),
			array(),
			new DateTimeImmutable( '2026-01-01T00:00:00+00:00' )
		);

		self::assertSame( Action::Allow, $pipeline->process( $submission, SubmissionBuilder::context() )->action() );
		self::assertCount( 0, $limiter->consumed );
	}

	/**
	 * Loopback traffic is never throttled: WP-CLI, cron and a local reverse proxy must not lock
	 * the site out of its own REST API.
	 *
	 * @return void
	 */
	public function test_loopback_is_not_throttled(): void {
		$limiter  = new FixedRateLimiter( RateLimitResult::denied( 60 ) );
		$pipeline = new RateLimitedPipeline( Pipeline::withDetectors( array() ), $limiter );

		$submission = SubmissionBuilder::comment()->withIp( '127.0.0.1' )->build();

		self::assertSame( Action::Allow, $pipeline->process( $submission, SubmissionBuilder::context() )->action() );
		self::assertCount( 0, $limiter->consumed );
	}

	/**
	 * Detector keys report the gate first, because it runs first.
	 *
	 * @return void
	 */
	public function test_detector_keys_include_the_gate(): void {
		$pipeline = new RateLimitedPipeline(
			Pipeline::withDetectors( array( new FixedDetector( DetectorKey::fromString( 'aaa.probe' ), 10, Reason::KeywordScore ) ) ),
			new FixedRateLimiter( RateLimitResult::allowed( 1 ) )
		);

		$keys = \array_map(
			static fn ( DetectorKey $key ): string => (string) $key,
			$pipeline->detectorKeys()
		);

		self::assertContains( 'rate_limit', $keys );
		self::assertSame( 'rate_limit', $keys[ \count( $keys ) - 1 ] );
	}
}
