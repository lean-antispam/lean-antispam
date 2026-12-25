<?php
/**
 * "Free ships nothing to the front end" as an invariant (ADR-097, P7.0).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Tests\Arch\Support\FunctionCalls;
use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * The free build ships zero bytes to a visitor: the only script this product ever enqueues is the
 * proof-of-work challenge, and that lives in the paid add-on (`pro/src/PowChallenge.php`).
 *
 * Why it matters commercially: cloud competitors add a JS file to every page view (CleanTalk's own
 * FAQ has "why is cleantalk_nocache.js loaded twice"), and a plugin that ships nothing can be sold on
 * Core Web Vitals instead of on promises. Why it matters as a test: the next "just a small inline
 * script" would quietly delete that advantage, and nobody would notice in review.
 */
final class NoFrontendAssetsTest extends TestCase {

	/**
	 * Anything that would put a file or a fragment in front of a visitor.
	 *
	 * @var list<string>
	 */
	private const FORBIDDEN = array(
		'wp_enqueue_script',
		'wp_enqueue_style',
		'wp_register_script',
		'wp_register_style',
		'wp_localize_script',
		'wp_add_inline_script',
		'wp_add_inline_style',
		'wp_print_scripts',
		'wp_print_styles',
	);

	/**
	 * The free build carries no assets at all.
	 *
	 * Admin-only assets are not the point of this gate and would narrow it (to the front-end hook),
	 * not break it — but today there are none either, so the strictest version is the honest one.
	 *
	 * @return void
	 */
	public function test_the_free_build_enqueues_nothing(): void {
		$violations = array();

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			$relative = SourceScanner::relativePath( $file );

			foreach ( FunctionCalls::in( $file ) as $call ) {
				if ( \in_array( $call['name'], self::FORBIDDEN, true ) ) {
					$violations[] = $relative . ':' . $call['line'] . ' ' . $call['name'];
				}
			}
		}

		self::assertSame(
			array(),
			$violations,
			"Free ships zero bytes to the front end (pro/ owns the challenge script):\n" . \implode( "\n", $violations )
		);
	}

	/**
	 * No inline `<script>` or `<style>` sneaks in through a PHP string either.
	 *
	 * @return void
	 */
	public function test_the_free_build_ships_no_inline_markup(): void {
		$violations = array();

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			$code = SourceScanner::codeWithoutComments( SourceScanner::read( $file ) );

			foreach ( array( '<script', '<style', 'onclick=' ) as $needle ) {
				if ( \str_contains( \strtolower( $code ), $needle ) ) {
					$violations[] = SourceScanner::relativePath( $file ) . ' contains ' . $needle;
				}
			}
		}

		self::assertSame( array(), $violations, \implode( "\n", $violations ) );
	}

	/**
	 * The gate is not vacuous: the one script in the product lives in the add-on.
	 *
	 * If this fails, either the challenge stopped shipping a script (fine — delete the test) or it
	 * moved into the free build (not fine: that is the advantage leaving).
	 *
	 * @return void
	 */
	public function test_the_only_script_belongs_to_the_paid_challenge(): void {
		$root = SourceScanner::projectRoot();
		$path = $root . '/pro/src/PowChallenge.php';

		if ( ! \is_readable( $path ) ) {
			self::markTestSkipped( 'The paid add-on is not present in this checkout.' );
		}

		self::assertContains( 'wp_enqueue_script', FunctionCalls::namesIn( $path ) );
	}
}
