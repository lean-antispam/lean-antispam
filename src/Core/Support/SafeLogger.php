<?php
/**
 * Decorator: a logger that can fail without failing the request (T9.9).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use Psr\Log\NullLogger;
use Stringable;
use Throwable;

/**
 * T9.9: a full disk means the log write throws. Telemetry is worth less than the form the
 * visitor is filling in, so the write is dropped and counted instead of propagated.
 */
final class SafeLogger implements LoggerInterface {

	/**
	 * Writes dropped because the sink failed.
	 *
	 * @var int
	 */
	private int $dropped = 0;

	/**
	 * Builds the decorator.
	 *
	 * @param LoggerInterface $inner Real sink; defaults to a no-op logger.
	 */
	public function __construct( private readonly LoggerInterface $inner = new NullLogger() ) {
	}

	/**
	 * Number of records the sink refused, for health reporting.
	 *
	 * @return int
	 */
	public function droppedCount(): int {
		return $this->dropped;
	}

	/**
	 * System is unusable.
	 *
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function emergency( string|Stringable $message, array $context = array() ): void {
		$this->log( LogLevel::EMERGENCY, $message, $context );
	}

	/**
	 * Action must be taken immediately.
	 *
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function alert( string|Stringable $message, array $context = array() ): void {
		$this->log( LogLevel::ALERT, $message, $context );
	}

	/**
	 * Critical conditions.
	 *
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function critical( string|Stringable $message, array $context = array() ): void {
		$this->log( LogLevel::CRITICAL, $message, $context );
	}

	/**
	 * Runtime errors.
	 *
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function error( string|Stringable $message, array $context = array() ): void {
		$this->log( LogLevel::ERROR, $message, $context );
	}

	/**
	 * Exceptional occurrences that are not errors.
	 *
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function warning( string|Stringable $message, array $context = array() ): void {
		$this->log( LogLevel::WARNING, $message, $context );
	}

	/**
	 * Normal but significant events.
	 *
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function notice( string|Stringable $message, array $context = array() ): void {
		$this->log( LogLevel::NOTICE, $message, $context );
	}

	/**
	 * Interesting events.
	 *
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function info( string|Stringable $message, array $context = array() ): void {
		$this->log( LogLevel::INFO, $message, $context );
	}

	/**
	 * Detailed debug information.
	 *
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function debug( string|Stringable $message, array $context = array() ): void {
		$this->log( LogLevel::DEBUG, $message, $context );
	}

	/**
	 * Logs with an arbitrary level, swallowing sink failures.
	 *
	 * @param mixed             $level PSR-3 level.
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 */
	public function log( mixed $level, string|Stringable $message, array $context = array() ): void {
		try {
			$this->inner->log( $level, $message, $context );
		} catch ( Throwable ) {
			++$this->dropped;
		}
	}
}
