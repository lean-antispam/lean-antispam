<?php
/**
 * Regression guard for the add-on entry file: the decisions that keep Plugin Check quiet for the
 * reasons we chose, and the ones the build would break silently.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every assertion maps to a deliberate choice in ADR-254 or to a rule Plugin Check enforces.
 */
final class ProHeaderTest extends TestCase {

	/**
	 * Raw contents of the add-on entry file.
	 *
	 * @var string
	 */
	private string $source = '';

	/**
	 * Loads the add-on entry file for inspection.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$path = ANTISPAM_ROOT . '/pro/lean-antispam-pro.php';

		if ( ! \is_file( $path ) ) {
			self::markTestSkipped( 'pro/ is not in this checkout — nothing to check (ADR-116).' );
		}

		$this->source = (string) \file_get_contents( $path );
	}

	/**
	 * The add-on shares the free plugin's text domain on purpose: one catalogue for both halves.
	 *
	 * @return void
	 */
	public function test_text_domain_stays_the_free_plugin_s_domain(): void {
		self::assertSame( 1, \preg_match( '/^[ \t\/*#@]*Text Domain:[ \t]*(?<domain>[a-z0-9-]+)[ \t]*$/mi', $this->source, $matches ) );
		self::assertSame( 'lean-antispam', $matches['domain'] ?? '' );
	}

	/**
	 * The free plugin is a hard dependency of the add-on, and WordPress 6.5+ enforces the header.
	 *
	 * @return void
	 */
	public function test_requires_the_free_plugin(): void {
		self::assertMatchesRegularExpression( '/^[ \t\/*#@]*Requires Plugins:[ \t]*lean-antispam[ \t]*$/mi', $this->source );
	}

	/**
	 * The header version and the constant must never drift apart (the release gate reads the header).
	 *
	 * @return void
	 */
	public function test_version_constant_matches_header(): void {
		self::assertSame( 1, \preg_match( '/^[ \t\/*#@]*Version:[ \t]*(?<version>[0-9]+\.[0-9]+\.[0-9]+)[ \t]*$/mi', $this->source, $matches ) );
		self::assertStringContainsString( "define( 'ANTISPAM_PRO_VERSION', '" . ( $matches['version'] ?? '' ) . "' );", $this->source );
	}

	/**
	 * Plugin Check's `missing_direct_file_access_protection` recognises only this exact guard shape.
	 *
	 * @return void
	 */
	public function test_autoloader_guard_is_the_canonical_shape(): void {
		$path = ANTISPAM_ROOT . '/pro/autoload.php';
		self::assertFileExists( $path );
		self::assertMatchesRegularExpression( '/defined\(\s*\'ABSPATH\'\s*\)\s*\|\|\s*exit;/', (string) \file_get_contents( $path ) );
	}
}
