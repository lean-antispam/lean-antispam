<?php
/**
 * T1.2 — Dependency direction: Core ← Platform, never sideways (docs/ARCHITECTURE.md §3).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Enforces the import matrix that makes a single Core shippable on several platforms.
 */
final class LayerDependencyTest extends TestCase {

	/**
	 * Core may only depend on itself and on PSR interfaces.
	 *
	 * @return void
	 */
	public function test_core_does_not_import_platform_code(): void {
		$files = SourceScanner::phpFiles( 'src/Core' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/Core is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			foreach ( SourceScanner::useStatements( SourceScanner::read( $file ) ) as $imported ) {
				if ( \str_starts_with( $imported, 'AntiSpam\\Platform' ) ) {
					$violations[] = SourceScanner::relativePath( $file ) . ' imports ' . $imported;
				}
			}
		}

		self::assertSame( array(), $violations, "Core must not import a platform adapter:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * One platform adapter must never depend on another (WordPress ↛ Standalone ↛ …).
	 *
	 * @return void
	 */
	public function test_platform_adapters_do_not_import_each_other(): void {
		$files = SourceScanner::phpFiles( 'src/Platform' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/Platform is empty — nothing to check until stage S3.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			$platform = $this->platformOf( $file );

			if ( '' === $platform ) {
				continue;
			}

			foreach ( SourceScanner::useStatements( SourceScanner::read( $file ) ) as $imported ) {
				if ( 1 !== \preg_match( '/^AntiSpam\\\\Platform\\\\(?<platform>[A-Za-z0-9_]+)(\\\\|$)/', $imported, $matches ) ) {
					continue;
				}

				if ( $matches['platform'] !== $platform ) {
					$violations[] = SourceScanner::relativePath( $file ) . ' imports ' . $imported;
				}
			}
		}

		self::assertSame( array(), $violations, "Platform adapters must not import each other:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * Core must not reach for infrastructure implementations living in Shared (T1.11).
	 *
	 * @return void
	 */
	public function test_core_does_not_import_shared_infrastructure(): void {
		$files = SourceScanner::phpFiles( 'src/Core' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/Core is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			foreach ( SourceScanner::useStatements( SourceScanner::read( $file ) ) as $imported ) {
				if ( \str_starts_with( $imported, 'AntiSpam\\Shared' ) ) {
					$violations[] = SourceScanner::relativePath( $file ) . ' imports ' . $imported;
				}
			}
		}

		self::assertSame( array(), $violations, "Core must receive its collaborators, not fetch them:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * Platform name from a path like src/Platform/WordPress/Adapter/Foo.php.
	 *
	 * @param string $file Absolute path.
	 * @return string
	 */
	private function platformOf( string $file ): string {
		$parts = \explode( '/', SourceScanner::relativePath( $file ) );

		return $parts[2] ?? '';
	}
}
