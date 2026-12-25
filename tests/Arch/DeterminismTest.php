<?php
/**
 * T1.10 — Determinism: no ambient time or randomness inside the engine (ADR-008).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Core reads time from ClockInterface and randomness from RandomInterface, so tests are reproducible.
 */
final class DeterminismTest extends TestCase {

	/**
	 * Functions that make behaviour depend on the wall clock or on entropy.
	 *
	 * @var list<string>
	 */
	private const FORBIDDEN_CALLS = array(
		'time',
		'microtime',
		'hrtime',
		'date',
		'gmdate',
		'strtotime',
		'mktime',
		'rand',
		'mt_rand',
		'random_int',
		'random_bytes',
		'uniqid',
		'wp_rand',
		'wp_generate_password',
	);

	/**
	 * Guards src/Core against non-injected clock and entropy.
	 *
	 * @return void
	 */
	public function test_core_does_not_read_clock_or_entropy_directly(): void {
		$files = SourceScanner::phpFiles( 'src/Core' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/Core is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			$tokens = SourceScanner::significantTokens( SourceScanner::read( $file ) );
			$count  = \count( $tokens );

			for ( $index = 0; $index < $count; $index++ ) {
				if ( \T_STRING !== $tokens[ $index ]['id'] ) {
					continue;
				}

				if ( ! \in_array( \strtolower( $tokens[ $index ]['text'] ), self::FORBIDDEN_CALLS, true ) ) {
					continue;
				}

				$previous = $tokens[ $index - 1 ] ?? null;
				$next     = $tokens[ $index + 1 ] ?? null;

				if ( null !== $previous && \T_OBJECT_OPERATOR === $previous['id'] ) {
					continue; // Method call on an injected collaborator.
				}

				if ( null !== $previous && \T_DOUBLE_COLON === $previous['id'] ) {
					continue; // Static call on an injected collaborator.
				}

				if ( null !== $next && '(' === $next['text'] ) {
					$violations[] = \sprintf( '%s:%d %s()', SourceScanner::relativePath( $file ), $tokens[ $index ]['line'], $tokens[ $index ]['text'] );
				}
			}
		}

		self::assertSame( array(), $violations, "Inject ClockInterface/RandomInterface instead:\n" . \implode( "\n", $violations ) );
	}
}
