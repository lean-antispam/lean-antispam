<?php
/**
 * Degradation reporting: the port boundary turns failures into records, never exceptions
 * (docs/TESTING.md T9.1–T9.3, T9.9, T9.17).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\ReputationRecord;
use AntiSpam\Core\Support\BreakerReputationProvider;
use AntiSpam\Core\Support\CircuitBreaker;
use AntiSpam\Core\Support\Result;
use AntiSpam\Core\Support\SafeLogger;
use AntiSpam\Tests\Support\CountingReputationProvider;
use AntiSpam\Tests\Support\FaultShimReputationProvider;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\RecordingEventDispatcher;
use AntiSpam\Tests\Support\RecordingLogger;
use AntiSpam\Tests\Support\ThrowingReputationProvider;
use AntiSpam\Core\Support\ServiceNotFound;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
use RuntimeException;

/**
 * Every degradation ends up as a Failure plus a log record plus an event (ADR-004).
 */
final class DegradationReportingTest extends TestCase {

	/**
	 * T9.9: a full disk drops the record instead of breaking the request.
	 *
	 * @return void
	 */
	public function test_safe_logger_swallows_sink_failures(): void {
		$safe = new SafeLogger( new RecordingLogger( '*' ) );

		$safe->emergency( 'e' );
		$safe->alert( 'a' );
		$safe->critical( 'c' );
		$safe->error( 'er' );
		$safe->warning( 'w' );
		$safe->notice( 'n' );
		$safe->info( 'i' );
		$safe->debug( 'd' );
		$safe->log( LogLevel::INFO, 'l' );

		self::assertSame( 9, $safe->droppedCount() );
	}

	/**
	 * Passing records through unchanged keeps log assertions in other tests honest.
	 *
	 * @return void
	 */
	public function test_safe_logger_passes_records_through(): void {
		$inner = new RecordingLogger();
		$safe  = new SafeLogger( $inner );

		$safe->warning( 'Reputation upstream degraded.', array( 'code' => 'reputation.timeout' ) );

		self::assertSame( array( LogLevel::WARNING ), $inner->levels() );
		self::assertSame( array( array( 'code' => 'reputation.timeout' ) ), $inner->contexts() );
		self::assertSame( 0, $safe->droppedCount() );
	}

	/**
	 * A returned failure is recorded, counted by the breaker and reported.
	 *
	 * @return void
	 */
	public function test_failure_is_logged_and_dispatched(): void {
		$logger  = new RecordingLogger();
		$events  = new RecordingEventDispatcher();
		$shim    = new FaultShimReputationProvider( 'timeout' );
		$breaker = new CircuitBreaker( new FrozenClock(), 3, 60, 120 );
		$subject = new BreakerReputationProvider( $shim, $breaker, $logger, $events );

		$result = $subject->lookup( $this->ip() );

		self::assertTrue( $result->isErr() );
		self::assertSame( 'reputation.timeout', $result->failure()?->code() );
		self::assertSame( $shim->calls, 1 );
		self::assertSame( array( LogLevel::WARNING ), $logger->levels() );
		self::assertSame(
			array(
				'reason' => Reason::ProviderDegraded->value,
				'code'   => 'reputation.timeout',
			),
			$logger->contexts()[0]
		);
		self::assertSame( array( 'reputation.degraded' ), $events->names() );
		self::assertSame( array( 'code' => 'reputation.timeout' ), $events->events[0][1] );
	}

	/**
	 * An escaping transport exception must not escape the port (T9.1).
	 *
	 * @return void
	 */
	public function test_thrown_exception_becomes_a_failure(): void {
		$subject = new BreakerReputationProvider(
			new ThrowingReputationProvider( new RuntimeException( 'transport: connect to https://api.example.test/?key=secret' ) ),
			new CircuitBreaker( new FrozenClock(), 3, 60, 120 ),
			new RecordingLogger()
		);

		$result = $subject->lookup( $this->ip() );

		self::assertTrue( $result->isErr() );
		self::assertSame( 'reputation.transport_error', $result->failure()?->code() );
		// The class name only: transport messages quote request URLs, and ours carry the API key.
		self::assertSame( 'RuntimeException', $result->failure()->detail() );
	}

	/**
	 * Namespaced exceptions are shortened to the class name, not to the whole path.
	 *
	 * @return void
	 */
	public function test_namespaced_exception_is_reported_by_class_name_only(): void {
		$subject = new BreakerReputationProvider(
			new ThrowingReputationProvider( new ServiceNotFound( 'http.upstream' ) ),
			new CircuitBreaker( new FrozenClock(), 3, 60, 120 )
		);

		$result = $subject->lookup( $this->ip() );

		self::assertSame( 'ServiceNotFound', $result->failure()?->detail() );
	}

	/**
	 * Once open, the upstream is not called at all and the caller sees a distinct code.
	 *
	 * @return void
	 */
	public function test_open_circuit_skips_the_upstream(): void {
		$logger  = new RecordingLogger();
		$events  = new RecordingEventDispatcher();
		$shim    = new FaultShimReputationProvider( 'http' );
		$breaker = new CircuitBreaker( new FrozenClock(), 1, 60, 120 );
		$subject = new BreakerReputationProvider( $shim, $breaker, $logger, $events );

		$subject->lookup( $this->ip() );
		$skipped = $subject->lookup( $this->ip() );

		self::assertSame( 1, $shim->calls );
		self::assertSame( 'reputation.circuit_open', $skipped->failure()?->code() );
		self::assertSame( 'retry after 120s', $skipped->failure()->detail() );
		self::assertSame( array( LogLevel::WARNING, LogLevel::ERROR, LogLevel::NOTICE ), $logger->levels() );
		self::assertSame( array( 'reputation.degraded', 'reputation.circuit_open' ), $events->names() );
		self::assertSame( array( 'code' => 'reputation.http' ), $events->events[1][1] );

		$contexts = $logger->contexts();

		self::assertSame(
			array(
				'reason'      => Reason::ProviderDegraded->value,
				'code'        => 'reputation.http',
				'retry_after' => 120,
			),
			$contexts[1]
		);
		self::assertSame(
			array(
				'reason'      => Reason::ProviderDegraded->value,
				'code'        => 'reputation.circuit_open',
				'retry_after' => 120,
			),
			$contexts[2]
		);
	}

	/**
	 * Alert noise matters: the open transition is reported once, not on every skip.
	 *
	 * @return void
	 */
	public function test_open_transition_is_reported_once(): void {
		$events  = new RecordingEventDispatcher();
		$shim    = new FaultShimReputationProvider( 'dns' );
		$breaker = new CircuitBreaker( new FrozenClock(), 2, 60, 120 );
		$subject = new BreakerReputationProvider( $shim, $breaker, new RecordingLogger(), $events );

		for ( $attempt = 0; $attempt < 5; $attempt++ ) {
			$subject->lookup( $this->ip() );
		}

		self::assertSame( 2, $shim->calls );
		self::assertSame(
			array( 'reputation.degraded', 'reputation.degraded', 'reputation.circuit_open' ),
			$events->names()
		);
	}

	/**
	 * T9.17 end to end: after cooldown one probe runs, and a success closes the breaker.
	 *
	 * @return void
	 */
	public function test_recovery_is_reported_after_cooldown(): void {
		$clock   = new FrozenClock();
		$logger  = new RecordingLogger();
		$events  = new RecordingEventDispatcher();
		$breaker = new CircuitBreaker( $clock, 1, 60, 120 );
		$flaky   = new CountingReputationProvider( Result::err( new Failure( 'reputation.tls' ) ) );
		$subject = new BreakerReputationProvider( $flaky, $breaker, $logger, $events );

		$subject->lookup( $this->ip() );
		self::assertTrue( $breaker->isOpen() );

		$clock->advance( 121 );
		$flaky->respondWith( Result::ok( ReputationRecord::unknown( $clock->now() ) ) );

		self::assertTrue( $subject->lookup( $this->ip() )->isOk() );
		self::assertFalse( $breaker->isOpen() );
		self::assertSame( 'reputation.recovered', $events->names()[ \count( $events->names() ) - 1 ] );
		self::assertSame( array( 'reason' => Reason::ProviderDegraded->value ), $events->events[ \count( $events->events ) - 1 ][1] );
		self::assertSame( LogLevel::INFO, $logger->levels()[ \count( $logger->levels() ) - 1 ] );
		self::assertSame( array( 'reason' => Reason::ProviderDegraded->value ), $logger->contexts()[ \count( $logger->contexts() ) - 1 ] );
	}

	/**
	 * A success clears the failure counter, so old failures cannot open the breaker later.
	 *
	 * @return void
	 */
	public function test_success_resets_the_failure_counter(): void {
		$clock   = new FrozenClock();
		$flaky   = new CountingReputationProvider( Result::err( new Failure( 'reputation.tls' ) ) );
		$breaker = new CircuitBreaker( $clock, 2, 60, 120 );
		$subject = new BreakerReputationProvider( $flaky, $breaker, new RecordingLogger() );

		$subject->lookup( $this->ip() );

		$flaky->respondWith( Result::ok( ReputationRecord::unknown( $clock->now() ) ) );
		self::assertTrue( $subject->lookup( $this->ip() )->isOk() );

		$flaky->respondWith( Result::err( new Failure( 'reputation.tls' ) ) );
		$subject->lookup( $this->ip() );

		self::assertFalse( $breaker->isOpen(), 'The failure before the success must not count.' );
	}

	/**
	 * The decorator must not change the cache identity of the provider it wraps.
	 *
	 * @return void
	 */
	public function test_hash_code_delegates_to_the_inner_provider(): void {
		$subject = new BreakerReputationProvider(
			new FaultShimReputationProvider( 'http', 'abuseipdb:none' ),
			new CircuitBreaker( new FrozenClock() )
		);

		self::assertSame( 'abuseipdb:none', $subject->hashCode() );
	}

	/**
	 * Address used by every case here.
	 *
	 * @return IpAddress
	 */
	private function ip(): IpAddress {
		return IpAddress::fromString( '203.0.113.7' );
	}
}
