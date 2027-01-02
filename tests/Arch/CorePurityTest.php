<?php
/**
 * T1.1 — Core must never depend on WordPress (docs/ARCHITECTURE.md §3).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * Blocks every WordPress symbol, superglobal and output construct from src/Core.
 */
final class CorePurityTest extends TestCase {

	/**
	 * WordPress functions that are easy to reach for in a plugin and fatal in a portable Core.
	 *
	 * @var list<string>
	 */
	private const FORBIDDEN_FUNCTIONS = array(
		'add_action',
		'add_filter',
		'remove_action',
		'remove_filter',
		'do_action',
		'apply_filters',
		'get_option',
		'update_option',
		'add_option',
		'delete_option',
		'get_transient',
		'set_transient',
		'__',
		'_e',
		'esc_html',
		'esc_attr',
		'esc_url',
		'esc_html__',
		'wp_kses_post',
		'sanitize_text_field',
		'wp_verify_nonce',
		'check_admin_referer',
		'current_user_can',
		'is_user_logged_in',
		'wp_remote_get',
		'wp_remote_post',
		'wp_json_encode',
		'wp_cache_get',
		'wp_cache_set',
		'wpdb',
		'register_rest_route',
		'get_current_user_id',
		'wp_salt',
	);

	/**
	 * Every file under src/Core must be portable PHP.
	 *
	 * @return void
	 */
	public function test_core_uses_no_wordpress_symbols(): void {
		$files = SourceScanner::phpFiles( 'src/Core' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/Core is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			$tokens = SourceScanner::significantTokens( SourceScanner::read( $file ) );

			foreach ( $tokens as $token ) {
				if ( \T_STRING === $token['id'] ) {
					$name = \strtolower( $token['text'] );

					if ( \in_array( $name, self::FORBIDDEN_FUNCTIONS, true ) ) {
						$violations[] = $this->describe( $file, $token['line'], $token['text'] );
						continue;
					}

					if ( \str_starts_with( $token['text'], 'WP_' ) ) {
						$violations[] = $this->describe( $file, $token['line'], $token['text'] );
					}
				}

				if ( \T_VARIABLE === $token['id'] && \str_starts_with( $token['text'], '$_' ) ) {
					$violations[] = $this->describe( $file, $token['line'], $token['text'] );
				}

				if ( \T_VARIABLE === $token['id'] && '$wpdb' === $token['text'] ) {
					$violations[] = $this->describe( $file, $token['line'], $token['text'] );
				}
			}
		}

		self::assertSame( array(), $violations, "Core must stay platform-agnostic (ARCHITECTURE §3):\n" . \implode( "\n", $violations ) );
	}

	/**
	 * Rendering and dying belong to adapters, never to the domain.
	 *
	 * @return void
	 */
	public function test_core_has_no_output_or_process_control(): void {
		$files = SourceScanner::phpFiles( 'src/Core' );

		if ( array() === $files ) {
			self::markTestSkipped( 'src/Core is empty — nothing to check until stage S1.' );
		}

		$violations = array();

		foreach ( $files as $file ) {
			foreach ( SourceScanner::significantTokens( SourceScanner::read( $file ) ) as $token ) {
				if ( \in_array( $token['id'], array( \T_ECHO, \T_PRINT, \T_EXIT, \T_EVAL ), true ) ) {
					$violations[] = $this->describe( $file, $token['line'], $token['text'] );
				}
			}
		}

		self::assertSame( array(), $violations, "Core must not echo, print, eval or exit:\n" . \implode( "\n", $violations ) );
	}

	/**
	 * Formats a violation as `path:line symbol`.
	 *
	 * @param string $file Absolute path.
	 * @param int    $line Line number.
	 * @param string $symbol Offending symbol.
	 * @return string
	 */
	private function describe( string $file, int $line, string $symbol ): string {
		return \sprintf( '%s:%d %s', SourceScanner::relativePath( $file ), $line, $symbol );
	}
}
