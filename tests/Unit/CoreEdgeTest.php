<?php
/**
 * Edge contracts of Core helpers (docs/TESTING.md T2, T11 mutation escapes).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\EarlyVerdict;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\RateLimitResult;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Engine\RateLimitedPipeline;
use AntiSpam\Core\Support\ProofOfWork;
use AntiSpam\Core\Support\UrlGuard;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\FixedRateLimiter;
use AntiSpam\Tests\Support\SubmissionBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Boundaries that a mutation run is expected to exercise: defaults, edges and direct API calls.
 */
final class CoreEdgeTest extends TestCase {

	/**
	 * EarlyVerdict factories and getters are part of the public API and carry their defaults.
	 *
	 * @return void
	 */
	public function test_early_verdict_api(): void {
		$allow = EarlyVerdict::allow();

		self::assertFalse( $allow->isDenied() );
		self::assertFalse( $allow->isEnforced() );
		self::assertNull( $allow->reason() );
		self::assertSame( 403, $allow->httpStatus() );
		self::assertSame( 0, $allow->retryAfterSeconds() );

		$recorded = EarlyVerdict::deny( Reason::EarlyListed, false );

		self::assertTrue( $recorded->isDenied() );
		self::assertFalse( $recorded->isEnforced() );
		self::assertSame( Reason::EarlyListed, $recorded->reason() );
		self::assertSame( 403, $recorded->httpStatus() );
		self::assertSame( 0, $recorded->retryAfterSeconds() );

		$enforced = EarlyVerdict::deny( Reason::RateLimited, true, 429, 60 );

		self::assertTrue( $enforced->isEnforced() );
		self::assertSame( 429, $enforced->httpStatus() );
		self::assertSame( 60, $enforced->retryAfterSeconds() );
	}

	/**
	 * Rate limiting: loopback is never throttled, an IPv6 address is bucketed by its /64 and the
	 * denial carries the policy numbers.
	 *
	 * @return void
	 */
	public function test_rate_limited_pipeline_edges(): void {
		$limiter  = new FixedRateLimiter( RateLimitResult::allowed( 4 ) );
		$inner    = Pipeline::withDetectors( array( new FixedDetector( DetectorKey::fromString( 'aaa.probe' ), 10, Reason::Honeypot ) ) );
		$pipeline = new RateLimitedPipeline( $inner, $limiter, new RateLimitPolicy( 5, 600 ) );

		$loopback = SubmissionBuilder::comment()->withIp( '127.0.0.1' )->build();
		$decision = $pipeline->process( $loopback, SubmissionBuilder::context() );

		self::assertSame( Action::Allow, $decision->action() );
		self::assertCount( 0, $limiter->consumed, 'loopback is never throttled' );

		$ipv6 = SubmissionBuilder::comment()->withIp( '2001:db8:abcd:1234::1' )->build();
		$pipeline->process( $ipv6, SubmissionBuilder::context() );

		self::assertCount( 1, $limiter->consumed );
		self::assertMatchesRegularExpression( '/^ip:[0-9a-f]{32}:comment$/', $limiter->consumed[0] );

		$keys = \array_map( 'strval', $pipeline->detectorKeys() );

		self::assertContains( 'aaa.probe', $keys );
		self::assertContains( 'rate_limit', $keys );
		self::assertCount( 2, $keys );

		$denied = new RateLimitedPipeline(
			$inner,
			new FixedRateLimiter( RateLimitResult::denied( 30 ) ),
			new RateLimitPolicy( 7, 900 )
		);

		$block = $denied->process( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() );

		self::assertSame( Action::Block, $block->action() );
		self::assertSame( 100, $block->score()->value() );
		self::assertSame( array( Reason::RateLimited ), $block->reasons() );
	}

	/**
	 * UrlGuard: scheme and host are case-insensitive, and the private/reserved rules are not bypassed
	 * by brackets, ports or a trailing dot.
	 *
	 * @return void
	 */
	public function test_url_guard_edges(): void {
		$guard = new UrlGuard();

		self::assertTrue( $guard->check( 'HTTPS://EXAMPLE.COM/path' )->isOk() );
		self::assertTrue( $guard->check( 'https://example.com:8080/path' )->isOk() );
		self::assertFalse( $guard->check( 'FTP://example.com/' )->isOk() );
		self::assertFalse( $guard->check( 'http://LOCALHOST/' )->isOk() );
		self::assertFalse( $guard->check( 'http://example.localhost/' )->isOk() );
		self::assertFalse( $guard->check( 'http://db.internal/' )->isOk() );
		self::assertFalse( $guard->check( 'http://[::1]/' )->isOk() );
		self::assertFalse( $guard->check( 'http://127.0.0.1:8080/' )->isOk() );
		self::assertFalse( $guard->check( 'http://example.com:6379/' )->isOk() );
		self::assertFalse( $guard->check( 'http://example.com:11211/' )->isOk() );
		self::assertFalse( $guard->check( '' )->isOk() );
		self::assertFalse( $guard->check( 'example.com/path' )->isOk() );
		self::assertFalse( $guard->check( 'http://169.254.169.254/latest/meta-data/' )->isOk() );
		self::assertFalse( $guard->check( 'http://[fe80::1]/' )->isOk() );
		self::assertFalse( $guard->check( 'http://[fd00::1]/' )->isOk() );
		self::assertTrue( $guard->check( 'http://[2606:4700::1111]/' )->isOk() );
		self::assertTrue( $guard->check( 'http://8.8.8.8/' )->isOk() );
	}

	/**
	 * ProofOfWork: partial bytes, boundary bit positions and counter/difficulty validation.
	 *
	 * @return void
	 */
	public function test_proof_of_work_edges(): void {
		self::assertSame( 7, ProofOfWork::leadingZeroBits( '01' ) );
		self::assertSame( 6, ProofOfWork::leadingZeroBits( '03' ) );
		self::assertSame( 15, ProofOfWork::leadingZeroBits( '0001' ) );
		self::assertSame( 0, ProofOfWork::leadingZeroBits( 'fe' ) );
		self::assertSame( 24, ProofOfWork::leadingZeroBits( '000000' ) );

		$seed       = 'seed-edge';
		$difficulty = ProofOfWork::MIN_DIFFICULTY;
		$counter    = ProofOfWork::solve( $seed, $difficulty );

		self::assertNotNull( $counter );
		self::assertTrue( ProofOfWork::matches( $seed, $counter, $difficulty ) );

		foreach ( array( '', 'abc', '-1', ' 1', '1.0', '1 ', 'x10' ) as $bad ) {
			self::assertFalse( ProofOfWork::matches( $seed, $bad, $difficulty ), 'counter "' . $bad . '" must be refused' );
		}

		self::assertFalse( ProofOfWork::matches( '', '0', $difficulty ) );
		self::assertFalse( ProofOfWork::matches( $seed, '', $difficulty ) );
		self::assertFalse( ProofOfWork::matches( $seed, $counter, ProofOfWork::MIN_DIFFICULTY - 1 ) );
		self::assertFalse( ProofOfWork::matches( $seed, $counter, ProofOfWork::MAX_DIFFICULTY + 1 ) );

		// Difficulty is inclusive at the exact number of leading zero bits.
		$bits = ProofOfWork::leadingZeroBits( \hash( 'sha256', $seed . ':' . $counter ) );

		self::assertTrue( ProofOfWork::matches( $seed, $counter, $bits ) );
		self::assertFalse( ProofOfWork::matches( $seed, $counter, $bits + 1 ) );

		// A limit of one counter tries counter "0" only.
		self::assertSame( null, ProofOfWork::solve( $seed, \PHP_INT_MAX, 1 ) );

		self::assertTrue( ProofOfWork::isDifficulty( ProofOfWork::MIN_DIFFICULTY ) );
		self::assertTrue( ProofOfWork::isDifficulty( ProofOfWork::MAX_DIFFICULTY ) );
		self::assertFalse( ProofOfWork::isDifficulty( ProofOfWork::MIN_DIFFICULTY - 1 ) );
		self::assertFalse( ProofOfWork::isDifficulty( ProofOfWork::MAX_DIFFICULTY + 1 ) );
		self::assertFalse( ProofOfWork::isDifficulty( 0 ) );

		// The limit is exclusive: the first counter is found at C + 1, never at C.
		$first = (int) $counter;

		self::assertNull( ProofOfWork::solve( $seed, $difficulty, $first ), 'a limit equal to the counter excludes it' );
		self::assertSame( $counter, ProofOfWork::solve( $seed, $difficulty, $first + 1 ) );
	}
}
