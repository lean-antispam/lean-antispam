<?php
/**
 * How a CLI command speaks, so the command itself never calls WP_CLI directly (ADR-099).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

/**
 * One very small port instead of eleven static calls: the command class becomes testable without a
 * WP-CLI process, and `failure()` is the only way to stop, which keeps exit codes honest (an error is
 * always worth a non-zero status).
 */
interface OutputInterface {

	/**
	 * Neutral line, for humans.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function line( string $message ): void;

	/**
	 * Machine-readable or tabular rows.
	 *
	 * @param list<array<string,scalar|null>> $rows Rows.
	 * @param list<string>                    $fields Field order.
	 * @param string                          $format table|csv|json|count.
	 * @return void
	 */
	public function items( array $rows, array $fields, string $format ): void;

	/**
	 * Success line; WP-CLI prints it in green.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function success( string $message ): void;

	/**
	 * Non-fatal warning.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function warning( string $message ): void;

	/**
	 * Fatal: prints and stops with a non-zero exit code.
	 *
	 * @param string $message Message.
	 * @return never
	 */
	public function failure( string $message );
}
