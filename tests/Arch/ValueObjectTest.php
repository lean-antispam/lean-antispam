<?php
/**
 * T1.8 — Value objects are final, immutable and expose behaviour instead of properties.
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Mutable domain objects are the root cause of "works in one request, breaks in another".
 */
final class ValueObjectTest extends TestCase {

	/**
	 * Every class in src/Core/Domain must be final.
	 *
	 * @return void
	 */
	public function test_domain_classes_are_final(): void {
		$files = $this->domainFiles();

		$violations = array();

		foreach ( $files as $file ) {
			foreach ( SourceScanner::classDeclarations( SourceScanner::read( $file ) ) as $declaration ) {
				if ( 'class' !== $declaration['kind'] || $declaration['isFinal'] ) {
					continue;
				}

				$violations[] = \sprintf( '%s:%d class %s must be final', SourceScanner::relativePath( $file ), $declaration['line'], $declaration['name'] );
			}
		}

		self::assertSame( array(), $violations, "Domain classes must be final:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * No public or protected properties: state changes go through behaviour.
	 *
	 * @return void
	 */
	public function test_domain_exposes_no_public_properties(): void {
		$files = $this->domainFiles();

		$violations = array();

		foreach ( $files as $file ) {
			$code = SourceScanner::codeWithoutComments( SourceScanner::read( $file ) );

			if ( 1 !== \preg_match_all( '/(?<modifiers>\b(?:public|protected)\b(?:\s+(?:readonly|static))*)\s+(?:\??[A-Za-z_\\\\][A-Za-z0-9_\\\\|]*\s+)?\$(?<name>[A-Za-z_][A-Za-z0-9_]*)/', $code, $matches, \PREG_SET_ORDER ) ) {
				continue;
			}

			foreach ( $matches as $match ) {
				$violations[] = \sprintf( '%s: %s $%s', SourceScanner::relativePath( $file ), $match['modifiers'], $match['name'] );
			}
		}

		self::assertSame( array(), $violations, "Domain state must be private:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * Domain files, or a skip when the stage has not landed yet.
	 *
	 * @return list<string>
	 */
	private function domainFiles(): array {
		$files = SourceScanner::phpFiles( 'src/Core/Domain' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/Core/Domain is empty — value objects land in stage S1.' );
		}

		return $files;
	}
}
