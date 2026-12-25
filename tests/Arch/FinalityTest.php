<?php
/**
 * T1.4 — Finality policy: final or abstract unless explicitly marked @extensible (ADR-005).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Accidental inheritance is the main source of untestable seams in PHP plugins.
 */
final class FinalityTest extends TestCase {

	/**
	 * Every class in src/ must be closed for inheritance or declared as a designed extension point.
	 *
	 * @return void
	 */
	public function test_classes_are_final_abstract_or_marked_extensible(): void {
		$files = SourceScanner::phpFiles( 'src' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/ is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			foreach ( SourceScanner::classDeclarations( SourceScanner::read( $file ) ) as $declaration ) {
				if ( 'class' !== $declaration['kind'] ) {
					continue;
				}

				if ( $declaration['isFinal'] || $declaration['isAbstract'] ) {
					continue;
				}

				if ( \str_contains( $declaration['doc'], '@extensible' ) ) {
					continue;
				}

				$violations[] = \sprintf(
					'%s:%d class %s is neither final nor abstract (add @extensible if inheritance is intentional)',
					SourceScanner::relativePath( $file ),
					$declaration['line'],
					$declaration['name']
				);
			}
		}

		self::assertSame( array(), $violations, "Finality policy violated:\n" . \implode( "\n", $violations ) );
	}
}
