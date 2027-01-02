<?php
/**
 * Degradation end to end: a dead upstream costs one log record, not a checkout
 * (docs/TESTING.md T9.1, T9.3, T9.9, T9.17).
 *
 * @package AntiSpam\Tests\Chaos
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Chaos;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Engine\ReputationPipeline;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\SubmissionBuilder;
use AntiSpam\Core\Support\BreakerReputationProvider;
use AntiSpam\Core\Support\ChainedReputationProvider;
use AntiSpam\Core\Support\CircuitBreaker;
use AntiSpam\Core\Support\SafeLogger;
use AntiSpam\Tests\Support\FaultShimReputationProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\RecordingEventDispatcher;
use AntiSpam\Tests\Support\RecordingLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;

/**
 * The breaker, the log and the events are the three places an outage becomes visible.
 */
final class DegradedUpstreamTest extends TestCase {

	/**
	 * T9.1–T9.3: an exception, a 500, a timeout, a DNS failure and a garbage body all end the same way.
	 *
	 * @param string $fault Fault kind understood by the shim.
	 * @return void
	 */
	#[DataProvider( 'faults' )]
	public function test_every_fault_kind_is_reported_as_a_failure( string $fault ): void {
		$logger  = new RecordingLogger();
		$events  = new RecordingEventDispatcher();
		$subject = new BreakerReputationProvider(
			new FaultShimReputationProvider( $fault, 'upstream', 'http' === $fault ),
			new CircuitBreaker( new FrozenClock(), 3, 60, 120 ),
			$logger,
			$events
		);

		$result = $subject->lookup( IpAddress::fromString( '203.0.113.11' ) );

		self::assertTrue( $result->isErr() );
		self::assertSame( array( LogLevel::WARNING ), $logger->levels() );
		self::assertSame( Reason::ProviderDegraded->value, $logger->contexts()[0]['reason'] );
		self::assertSame( array( 'reputation.degraded' ), $events->names() );
	}

	/**
	 * T9.1: with every upstream failing, the configured fail mode decides — the form still submits.
	 *
	 * @return void
	 */
	public function test_fail_open_keeps_the_site_working(): void {
		$logger  = new RecordingLogger();
		$chain   = new ChainedReputationProvider(
			array(
				new FaultShimReputationProvider( 'dns', 'upstream-a' ),
				new FaultShimReputationProvider( 'garbage', 'upstream-b' ),
			)
		);
		$subject = new BreakerReputationProvider( $chain, new CircuitBreaker( new FrozenClock(), 2, 60, 120 ), $logger );

		$result = $subject->lookup( IpAddress::fromString( '203.0.113.12' ) );
		$policy = DecisionPolicy::defaults();

		self::assertTrue( $result->isErr() );
		self::assertSame( Action::Allow, $policy->degraded( FailMode::FailOpen ) );
		self::assertSame( Reason::ProviderDegraded->value, $logger->contexts()[0]['reason'] );
	}

	/**
	 * T9.3: an open breaker means zero attempts, so a flood of requests is not a retry storm.
	 *
	 * @return void
	 */
	public function test_open_breaker_absorbs_a_burst(): void {
		$shim    = new FaultShimReputationProvider( 'timeout' );
		$breaker = new CircuitBreaker( new FrozenClock(), 2, 60, 120 );
		$subject = new BreakerReputationProvider( $shim, $breaker, new RecordingLogger() );

		for ( $attempt = 0; $attempt < 1_000; $attempt++ ) {
			self::assertTrue( $subject->lookup( IpAddress::fromString( '203.0.113.13' ) )->isErr() );
		}

		self::assertSame( 2, $shim->calls );
	}

	/**
	 * T9.9: a full disk on the log write drops the record, not the lookup.
	 *
	 * @return void
	 */
	public function test_full_disk_does_not_block_the_lookup(): void {
		$sink    = new RecordingLogger( '*' );
		$logger  = new SafeLogger( $sink );
		$subject = new BreakerReputationProvider(
			new FaultShimReputationProvider( 'http' ),
			new CircuitBreaker( new FrozenClock(), 5, 60, 120 ),
			$logger
		);

		$result = $subject->lookup( IpAddress::fromString( '203.0.113.14' ) );

		self::assertTrue( $result->isErr() );
		self::assertSame( 'reputation.http', $result->failure()?->code() );
		self::assertSame( array(), $sink->entries );
		self::assertGreaterThan( 0, $logger->droppedCount() );
	}

	/**
	 * T9.17: a failing half-open probe reopens the breaker instead of letting traffic through.
	 *
	 * @return void
	 */
	public function test_failed_probe_reopens_the_circuit(): void {
		$clock   = new FrozenClock();
		$shim    = new FaultShimReputationProvider( 'tls' );
		$breaker = new CircuitBreaker( $clock, 1, 60, 120 );
		$subject = new BreakerReputationProvider( $shim, $breaker, new RecordingLogger() );
		$ip      = IpAddress::fromString( '203.0.113.15' );

		$subject->lookup( $ip );
		self::assertTrue( $breaker->isOpen() );

		$clock->advance( 121 );
		self::assertSame( 'reputation.tls', $subject->lookup( $ip )->failure()?->code() );

		self::assertTrue( $breaker->isOpen() );
		self::assertSame( 120, $breaker->retryAfterSeconds() );
		self::assertSame( 2, $shim->calls );
	}

	/**
	 * The whole chain end to end: an upstream that never answers turns into an allow with the
	 * degradation recorded — or a review under fail-closed — and asks nothing more of the network
	 * once the breaker is open (ADR-270).
	 *
	 * @return void
	 */
	public function test_degraded_lookup_reaches_the_decision(): void {
		$shim       = new FaultShimReputationProvider( 'timeout' );
		$breaker    = new CircuitBreaker( new FrozenClock(), 1, 60, 120 );
		$open       = new BreakerReputationProvider( $shim, $breaker, new RecordingLogger() );
		$scoring    = Pipeline::withDetectors(
			array( new FixedDetector( DetectorKey::fromString( 'test.signal' ), 50 ) )
		);
		$submission = SubmissionBuilder::comment()->build();
		$context    = SubmissionBuilder::context();

		$fail_open     = new ReputationPipeline( $scoring, $open, DecisionPolicy::defaults(), FailMode::FailOpen );
		$open_decision = $fail_open->process( $submission, $context );

		self::assertSame( Action::Allow, $open_decision->action() );
		self::assertContains( Reason::ProviderDegraded, $open_decision->reasons() );

		$fail_closed     = new ReputationPipeline( $scoring, $open, DecisionPolicy::defaults(), FailMode::FailClosed );
		$closed_decision = $fail_closed->process( $submission, $context );

		self::assertSame( Action::Review, $closed_decision->action() );
		self::assertContains( Reason::ProviderDegraded, $closed_decision->reasons() );
		self::assertSame( 1, $shim->calls, 'an open breaker must absorb the second lookup without a call' );
	}

	/**
	 * Fault kinds understood by the shim.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function faults(): array {
		return array(
			'http 500'     => array( 'http' ),
			'timeout'      => array( 'timeout' ),
			'dns failure'  => array( 'dns' ),
			'tls failure'  => array( 'tls' ),
			'garbage body' => array( 'garbage' ),
		);
	}
}
