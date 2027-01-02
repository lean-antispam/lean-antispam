<?php
/**
 * PHP 8.1 is the declared floor (plugin header "Requires PHP"): syntax that only parses on 8.2+ must
 * never enter `src/`, because the whole plugin would fatal on activation (found by T12 matrix).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use PHPUnit\Framework\TestCase;

/**
 * Scans the shipped PHP for the 8.2-only constant-expression forms that a lint on 8.3 cannot see.
 */
final class Php81CompatibilityTest extends TestCase {

	/**
	 * Every shipped PHP file.
	 *
	 * @return list<string>
	 */
	private function files(): array {
		$files = array();

		foreach ( array( 'src', 'pro/src' ) as $dir ) {
			$root = __DIR__ . '/../../' . $dir;

			if ( ! \is_dir( $root ) ) {
				continue;
			}

			$iterator = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root ) );

			foreach ( $iterator as $file ) {
				if ( $file instanceof \SplFileInfo && 'php' === $file->getExtension() ) {
					$files[] = $file->getPathname();
				}
			}
		}

		return $files;
	}

	/**
	 * An enum case property is not a constant expression on PHP 8.1, so no default parameter or
	 * constant may read `->value`.
	 *
	 * @return void
	 */
	public function test_no_enum_property_in_constant_expressions(): void {
		$offenders = array();

		foreach ( $this->files() as $path ) {
			$source = (string) \file_get_contents( $path );

			if ( 1 === \preg_match( '/function\s+\w+\s*\([^)]*=\s*\\\\?[A-Za-z_][A-Za-z0-9_\\\\]*::[A-Za-z_][A-Za-z0-9_]*->value/', $source ) ) {
				$offenders[] = $path . ' (default parameter)';
			}

			if ( 1 === \preg_match( '/(?:public|private|protected)?\s*const\s+[A-Z_][A-Z0-9_]*\s*=\s*[^;]*->value/', $source ) ) {
				$offenders[] = $path . ' (constant)';
			}
		}

		self::assertSame( array(), $offenders, 'PHP 8.1 cannot evaluate `Enum::Case->value` as a constant expression' );
	}

	/**
	 * `readonly class` is PHP 8.2; 8.1 only has `readonly` properties.
	 *
	 * @return void
	 */
	public function test_no_readonly_classes(): void {
		$offenders = array();

		foreach ( $this->files() as $path ) {
			if ( 1 === \preg_match( '/\breadonly\s+(?:final\s+|abstract\s+)?class\b/', (string) \file_get_contents( $path ) ) ) {
				$offenders[] = $path;
			}
		}

		self::assertSame( array(), $offenders, 'readonly classes are PHP 8.2+' );
	}
}
