<?php
/**
 * Decorator: skips a failing reputation upstream and reports the degradation (ADR-004, T9.1–T9.3).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\EventDispatcherInterface;
use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The port boundary: an adapter may throw (transport) or return a failure (bad payload), and
 * neither may reach the caller as an exception. Every failure becomes a `Failure` plus a log
 * record and an event the platform can turn into an alert.
 */
final class BreakerReputationProvider implements ReputationProviderInterface {

	/**
	 * Builds the decorator.
	 *
	 * @param ReputationProviderInterface $inner Inner provider.
	 * @param CircuitBreaker              $breaker Breaker guarding the inner provider.
	 * @param LoggerInterface             $logger Sink for degradation records.
	 * @param EventDispatcherInterface    $events Telemetry for alerts.
	 */
	public function __construct(
		private readonly ReputationProviderInterface $inner,
		private readonly CircuitBreaker $breaker,
		private readonly LoggerInterface $logger = new NullLogger(),
		private readonly EventDispatcherInterface $events = new NullEventDispatcher()
	) {
	}

	/**
	 * Identity is the inner provider's: caching sits outside the breaker.
	 *
	 * @return string
	 */
	public function hashCode(): string {
		return $this->inner->hashCode();
	}

	/**
	 * Looks the subject up unless the breaker is open.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address, if any.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord> Successful value is a record; failures carry a Failure.
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		$wasDegraded = CircuitState::Closed !== $this->breaker->state();

		if ( ! $this->breaker->allowsProbe() ) {
			$retryAfter = $this->breaker->retryAfterSeconds();

			$this->logger->notice(
				'Reputation lookup skipped: circuit is open.',
				array(
					'reason'      => Reason::ProviderDegraded->value,
					'code'        => 'reputation.circuit_open',
					'retry_after' => $retryAfter,
				)
			);

			return Result::err( new Failure( 'reputation.circuit_open', 'retry after ' . $retryAfter . 's' ) );
		}

		try {
			$result = $this->inner->lookup( $ip, $email );
		} catch ( Throwable $exception ) {
			return $this->degraded( new Failure( 'reputation.transport_error', self::describe( $exception ) ) );
		}

		if ( $result->isErr() ) {
			return $this->degraded( $result->failure() ?? new Failure( 'reputation.unknown' ) );
		}

		$this->breaker->recordSuccess();

		if ( $wasDegraded ) {
			$this->logger->info(
				'Reputation upstream recovered.',
				array( 'reason' => Reason::ProviderDegraded->value )
			);
			$this->events->dispatch( 'reputation.recovered', array( 'reason' => Reason::ProviderDegraded->value ) );
		}

		return $result;
	}

	/**
	 * Records a failed call; the open transition is alerted once, not on every failure.
	 *
	 * A failed half-open probe re-opens the circuit without a second `reputation.circuit_open`:
	 * the `reputation.degraded` emitted right here already carries the reason.
	 *
	 * @param Failure $failure Failure to hand back to the caller.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord> Always an error result.
	 */
	private function degraded( Failure $failure ): Result {
		$wasClosed = CircuitState::Closed === $this->breaker->state();

		$this->breaker->recordFailure();

		$this->logger->warning(
			'Reputation upstream degraded.',
			array(
				'reason' => Reason::ProviderDegraded->value,
				'code'   => $failure->code(),
			)
		);
		$this->events->dispatch( 'reputation.degraded', array( 'code' => $failure->code() ) );

		if ( $wasClosed && $this->breaker->isOpen() ) {
			$this->logger->error(
				'Reputation circuit opened: upstream is not answering.',
				array(
					'reason'      => Reason::ProviderDegraded->value,
					'code'        => $failure->code(),
					'retry_after' => $this->breaker->retryAfterSeconds(),
				)
			);
			$this->events->dispatch( 'reputation.circuit_open', array( 'code' => $failure->code() ) );
		}

		return Result::err( $failure );
	}

	/**
	 * Short, PII-free description of a transport exception.
	 *
	 * The message is deliberately class-only: transport exceptions love to quote the request URL,
	 * and our upstream URL carries the site owner's API key.
	 *
	 * @param Throwable $exception Caught exception.
	 * @return string
	 */
	private static function describe( Throwable $exception ): string {
		$class = $exception::class;
		$cut   = \strrpos( $class, '\\' );

		return \substr( false === $cut ? $class : \substr( $class, $cut + 1 ), 0, 60 );
	}
}
