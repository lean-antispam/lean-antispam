<?php
/**
 * T1.7 — Interface segregation: a port never grows past three methods (ARCHITECTURE.md §4).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Fat interfaces force every adapter (and every test double) to implement things it never uses.
 */
final class InterfaceSizeTest extends TestCase {

	/**
	 * Guards the 1–3 method rule for src/Core/Contract.
	 *
	 * @return void
	 */
	public function test_ports_declare_at_most_three_methods(): void {
		$files = SourceScanner::phpFiles( 'src/Core/Contract' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/Core/Contract is empty — ports land in stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			$methods = SourceScanner::methodSignatures( SourceScanner::read( $file ) );

			if ( \count( $methods ) <= 3 ) {
				continue;
			}

			$violations[] = \sprintf(
				'%s declares %d methods (max 3): %s',
				SourceScanner::relativePath( $file ),
				\count( $methods ),
				\implode( ', ', $methods )
			);
		}

		self::assertSame( array(), $violations, "Ports are too large:\n" . \implode( "\n", $violations ) );
	}
}
