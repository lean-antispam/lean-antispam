<?php
/**
 * T1.6 — Superglobals are read once, in the WordPress adapter, and passed in explicitly.
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Request state must enter the engine as value objects, never as ambient globals.
 */
final class SuperglobalTest extends TestCase {

	/**
	 * Only src/Platform/WordPress/Adapter/ may touch $_SERVER, $_POST and friends.
	 *
	 * @return void
	 */
	public function test_superglobals_are_confined_to_the_wordpress_adapter(): void {
		$files = SourceScanner::phpFiles( 'src' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/ is empty — nothing to check until stage S1.' );
		}

		$allowedPrefix = 'src/Platform/WordPress/Adapter/';
		$violations    = array();

		foreach ( $files as $file ) {
			$relative = SourceScanner::relativePath( $file );

			if ( \str_starts_with( $relative, $allowedPrefix ) ) {
				continue;
			}

			foreach ( SourceScanner::significantTokens( SourceScanner::read( $file ) ) as $token ) {
				if ( \T_VARIABLE !== $token['id'] ) {
					continue;
				}

				if ( \preg_match( '/^\$_(SERVER|GET|POST|COOKIE|REQUEST|FILES|ENV|SESSION)$/', $token['text'] ) === 1 ) {
					$violations[] = \sprintf( '%s:%d %s', $relative, $token['line'], $token['text'] );
				}
			}
		}

		self::assertSame( array(), $violations, "Superglobals outside {$allowedPrefix}:\n" . \implode( "\n", $violations ) );
	}
}
