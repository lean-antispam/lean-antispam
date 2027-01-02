<?php
/**
 * Test double: output that records instead of printing (ADR-099).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Platform\WordPress\Cli\OutputInterface;

/**
 * Records everything and throws on `failure()`, which is the only way a command can stop — so a test
 * asserts a refusal exactly the way WP-CLI would report it: a message, and a non-zero exit behind it.
 */
final class RecordingOutput implements OutputInterface {

	/**
	 * Plain lines.
	 *
	 * @var list<string>
	 */
	public array $lines = array();

	/**
	 * Row sets, in order: ['rows' => …, 'fields' => …, 'format' => …].
	 *
	 * @var list<array{rows:list<array<string,mixed>>,fields:list<string>,format:string}>
	 */
	public array $tables = array();

	/**
	 * Success lines.
	 *
	 * @var list<string>
	 */
	public array $successes = array();

	/**
	 * Warnings.
	 *
	 * @var list<string>
	 */
	public array $warnings = array();

	/**
	 * Records a line.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function line( string $message ): void {
		$this->lines[] = $message;
	}

	/**
	 * Records a row set.
	 *
	 * @param list<array<string,scalar|null>> $rows Rows.
	 * @param list<string>                    $fields Fields.
	 * @param string                          $format Format.
	 * @return void
	 */
	public function items( array $rows, array $fields, string $format ): void {
		$this->tables[] = array(
			'rows'   => $rows,
			'fields' => $fields,
			'format' => $format,
		);
	}

	/**
	 * Records a success.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function success( string $message ): void {
		$this->successes[] = $message;
	}

	/**
	 * Records a warning.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function warning( string $message ): void {
		$this->warnings[] = $message;
	}

	/**
	 * Throws: this is where WP-CLI would exit non-zero.
	 *
	 * @param string $message Message.
	 * @return never
	 * @throws CliFailureException Always — the exception is the assertion surface.
	 */
	public function failure( string $message ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- a test double: the message is asserted, never rendered.
		throw new CliFailureException( $message );
	}

	/**
	 * Rows of the last row set, or an empty list.
	 *
	 * @return list<array<string,mixed>>
	 */
	public function lastRows(): array {
		$last = $this->tables[ \count( $this->tables ) - 1 ] ?? null;

		return null === $last ? array() : $last['rows'];
	}

	/**
	 * Last row set as a field => value map, which is what `status` and `explain` produce.
	 *
	 * @return array<string,string>
	 */
	public function lastFields(): array {
		$out = array();

		foreach ( $this->lastRows() as $row ) {
			if ( isset( $row['field'], $row['value'] ) ) {
				$out[ (string) $row['field'] ] = (string) $row['value'];
			}
		}

		return $out;
	}
}
