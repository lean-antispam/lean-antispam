<?php
/**
 * Regression guard for the plugin entry file: header fields, guards and absence of load-time logic.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Every assertion here maps to a rule that, once broken, silently breaks installation or review.
 */
final class PluginHeaderTest extends TestCase {

	/**
	 * Raw contents of the plugin entry file.
	 *
	 * @var string
	 */
	private string $source = '';

	/**
	 * Loads the entry file for inspection.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$path = ANTISPAM_ROOT . '/lean-antispam.php';
		self::assertFileExists( $path );
		$this->source = (string) file_get_contents( $path );
	}

	/**
	 * WordPress will not list the plugin without these header fields.
	 *
	 * @return void
	 */
	public function test_header_declares_required_fields(): void {
		$fields = array( 'Plugin Name', 'Description', 'Version', 'Requires at least', 'Requires PHP', 'License', 'Text Domain', 'Domain Path' );

		foreach ( $fields as $field ) {
			self::assertMatchesRegularExpression(
				'/^[ \t\/*#@]*' . preg_quote( $field, '/' ) . ':(.*)$/mi',
				$this->source,
				sprintf( 'Plugin header field "%s" is missing from lean-antispam.php.', $field )
			);
		}
	}

	/**
	 * Minimum PHP is part of the supported matrix (docs/TESTING.md T12).
	 *
	 * @return void
	 */
	public function test_requires_php_at_least_8_1(): void {
		self::assertSame( 1, preg_match( '/^[ \t\/*#@]*Requires PHP:[ \t]*(?<version>[0-9.]+)[ \t]*$/mi', $this->source, $matches ) );
		self::assertTrue( version_compare( $matches['version'] ?? '0', '8.1', '>=' ), 'Requires PHP must be 8.1 or newer.' );
	}

	/**
	 * The text domain must equal the plugin slug so all translations resolve.
	 *
	 * @return void
	 */
	public function test_text_domain_matches_slug(): void {
		self::assertSame( 1, preg_match( '/^[ \t\/*#@]*Text Domain:[ \t]*(?<domain>[a-z0-9-]+)[ \t]*$/mi', $this->source, $matches ) );
		self::assertSame( 'lean-antispam', $matches['domain'] ?? '' );
	}

	/**
	 * Direct file access must be impossible.
	 *
	 * @return void
	 */
	public function test_abspath_guard_is_present(): void {
		self::assertMatchesRegularExpression( '/defined\(\s*\'ABSPATH\'\s*\)\s*\|\|\s*exit;/', $this->source );
	}

	/**
	 * Strict types keep the entry file honest about scalar coercion.
	 *
	 * @return void
	 */
	public function test_declares_strict_types(): void {
		self::assertMatchesRegularExpression( '/^<\?php\s*\n(?:.*\n)*?declare\(\s*strict_types\s*=\s*1\s*\);/m', $this->source );
	}

	/**
	 * Hooks registered at load time break plugin ordering and cannot be unhooked (ARCHITECTURE §9).
	 *
	 * @return void
	 */
	public function test_registers_no_hooks_at_load_time(): void {
		self::assertSame( 0, preg_match( '/\b(add_action|add_filter|register_activation_hook|register_deactivation_hook)\s*\(/', $this->source ) );
	}

	/**
	 * The header version and the constant must never drift apart.
	 *
	 * @return void
	 */
	public function test_version_constant_matches_header(): void {
		self::assertSame( 1, preg_match( '/^[ \t\/*#@]*Version:[ \t]*(?<version>[0-9]+\.[0-9]+\.[0-9]+)[ \t]*$/mi', $this->source, $matches ) );
		self::assertStringContainsString( "define( 'ANTISPAM_VERSION', '" . ( $matches['version'] ?? '' ) . "' );", $this->source );
	}

	/**
	 * Debug leftovers must never reach a released package (docs/PLAN.md rule 5).
	 *
	 * @return void
	 */
	public function test_has_no_debug_leftovers(): void {
		self::assertSame( 0, preg_match( '/\b(var_dump|print_r|dd|dump|error_log)\s*\(/', $this->source ) );
	}
}
