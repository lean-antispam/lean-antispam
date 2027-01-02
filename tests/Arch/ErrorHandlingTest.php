<?php
/**
 * T1.5 — No silenced errors, no empty catch, no debug output (ARCHITECTURE.md §7).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * A plugin that hides errors is indistinguishable from a plugin that swallows spam.
 */
final class ErrorHandlingTest extends TestCase {

	/**
	 * Functions that must never appear in shipped code.
	 *
	 * @var list<string>
	 */
	private const DEBUG_FUNCTIONS = array( 'var_dump', 'var_export', 'print_r', 'error_log', 'debug_print_backtrace', 'dd' );

	/**
	 * Error suppression and process termination are forbidden.
	 *
	 * @return void
	 */
	public function test_no_error_suppression_or_process_exit(): void {
		$files = SourceScanner::phpFiles( 'src' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/ is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			foreach ( SourceScanner::significantTokens( SourceScanner::read( $file ) ) as $token ) {
				if ( '@' === $token['text'] ) {
					$violations[] = \sprintf( '%s:%d error suppression @', SourceScanner::relativePath( $file ), $token['line'] );
				}

				if ( \T_EXIT === $token['id'] ) {
					$violations[] = \sprintf( '%s:%d exit/die', SourceScanner::relativePath( $file ), $token['line'] );
				}
			}
		}

		self::assertSame( array(), $violations, "Forbidden constructs in src/:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * Empty catch blocks hide provider failures instead of recording them.
	 *
	 * @return void
	 */
	public function test_no_empty_catch_blocks(): void {
		$files = SourceScanner::phpFiles( 'src' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/ is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			$tokens = SourceScanner::significantTokens( SourceScanner::read( $file ) );
			$count  = \count( $tokens );

			for ( $index = 0; $index < $count; $index++ ) {
				if ( \T_CATCH !== $tokens[ $index ]['id'] ) {
					continue;
				}

				$bodyStart = null;

				for ( $cursor = $index + 1; $cursor < $count; $cursor++ ) {
					if ( '{' === $tokens[ $cursor ]['text'] ) {
						$bodyStart = $cursor;
						break;
					}

					if ( ';' === $tokens[ $cursor ]['text'] ) {
						break;
					}
				}

				if ( null === $bodyStart ) {
					continue;
				}

				$next = $tokens[ $bodyStart + 1 ] ?? null;

				if ( null !== $next && '}' === $next['text'] ) {
					$violations[] = \sprintf( '%s:%d empty catch block', SourceScanner::relativePath( $file ), $tokens[ $index ]['line'] );
				}
			}
		}

		self::assertSame( array(), $violations, "Empty catch blocks found:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * Debug helpers belong in a debugger, not in a release package.
	 *
	 * @return void
	 */
	public function test_no_debug_function_calls(): void {
		$files = SourceScanner::phpFiles( 'src' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/ is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			$tokens = SourceScanner::significantTokens( SourceScanner::read( $file ) );
			$count  = \count( $tokens );

			for ( $index = 0; $index < $count; $index++ ) {
				if ( \T_STRING !== $tokens[ $index ]['id'] ) {
					continue;
				}

				if ( ! \in_array( \strtolower( $tokens[ $index ]['text'] ), self::DEBUG_FUNCTIONS, true ) ) {
					continue;
				}

				$next = $tokens[ $index + 1 ] ?? null;

				if ( null !== $next && '(' === $next['text'] ) {
					$violations[] = \sprintf( '%s:%d %s()', SourceScanner::relativePath( $file ), $tokens[ $index ]['line'], $tokens[ $index ]['text'] );
				}
			}
		}

		self::assertSame( array(), $violations, "Debug calls in src/:\n" . \implode( "\n", $violations ) );
	}
}
