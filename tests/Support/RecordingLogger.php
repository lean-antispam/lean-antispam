<?php
/**
 * Test double: PSR-3 logger that records every record, and can fail like a full disk (T9.9).
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;

/**
 * With `$throwFor` set, records of that level (or all levels with `*`) raise instead of recording,
 * which is what a sink does when the disk is full or the stream is closed.
 */
final class RecordingLogger extends AbstractLogger {

	/**
	 * Recorded entries: [level, message, context].
	 *
	 * @var list<array{0:mixed,1:string,2:array<string,mixed>}>
	 */
	public array $entries = array();

	/**
	 * Builds the double.
	 *
	 * @param string $throwFor Level that raises ("*" for every level), or "" to never raise.
	 */
	public function __construct( private readonly string $throwFor = '' ) {
	}

	/**
	 * Records or raises.
	 *
	 * @param mixed             $level PSR-3 level.
	 * @param string|Stringable $message Message.
	 * @param array<mixed>      $context Context.
	 * @return void
	 * @throws RuntimeException When configured to fail for this level.
	 */
	public function log( $level, string|Stringable $message, array $context = array() ): void {
		if ( '*' === $this->throwFor || $this->throwFor === $level ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- exception message is asserted in tests, never rendered.
			throw new RuntimeException( 'log sink full' );
		}

		$this->entries[] = array( $level, (string) $message, $context );
	}

	/**
	 * Levels recorded so far.
	 *
	 * @return list<mixed>
	 */
	public function levels(): array {
		return \array_map(
			static fn ( array $entry ): mixed => $entry[0],
			$this->entries
		);
	}

	/**
	 * Contexts recorded so far.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function contexts(): array {
		return \array_map(
			static fn ( array $entry ): array => $entry[2],
			$this->entries
		);
	}
}
