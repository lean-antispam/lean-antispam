<?php
/**
 * WP-CLI implementation of the output port (ADR-099).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

/**
 * The only place in the plugin that touches `WP_CLI`. Everything else takes `OutputInterface`, which is
 * why the command logic is covered by ordinary unit tests instead of a WP-CLI subprocess.
 */
final class WpCliOutput implements OutputInterface {

	/**
	 * Plain line.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function line( string $message ): void {
		\WP_CLI::log( $message );
	}

	/**
	 * Rows through the WP-CLI formatter, so `--format` behaves like every other command on the box.
	 *
	 * @param list<array<string,scalar|null>> $rows Rows.
	 * @param list<string>                    $fields Field order.
	 * @param string                          $format table|csv|json|count.
	 * @return void
	 */
	public function items( array $rows, array $fields, string $format ): void {
		if ( 'count' === $format ) {
			\WP_CLI::log( (string) \count( $rows ) );

			return;
		}

		\WP_CLI\Utils\format_items( $format, $rows, $fields );
	}

	/**
	 * Success line.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function success( string $message ): void {
		\WP_CLI::success( $message );
	}

	/**
	 * Warning line.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	public function warning( string $message ): void {
		\WP_CLI::warning( $message );
	}

	/**
	 * Error line and a non-zero exit.
	 *
	 * @param string $message Message.
	 * @return never
	 */
	public function failure( string $message ) {
		\WP_CLI::error( $message );
	}
}
