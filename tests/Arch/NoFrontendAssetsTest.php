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
 * The free build ships zero bytes to a visitor: the only scripts this product ever enqueues are the
 * wp-admin skin script (`assets/admin.js`, ADR-263) and the proof-of-work challenge in the paid
 * add-on (`pro/src/PowChallenge.php`) — both in wp-admin or behind the add-on, never on a page view.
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
	 * The free build carries no assets at all, with one reviewed exception (ADR-243, ADR-263): the admin
	 * skin enqueues a single stylesheet and a single script on our own screens, and nowhere else.
	 *
	 * ADR-177 asked for exactly that shape — one allowed call site, everything else forbidden — so
	 * the exception is named here rather than the gate being loosened to "admin assets are fine".
	 *
	 * @return void
	 */
	public function test_the_free_build_enqueues_nothing(): void {
		$violations = array();

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			$relative = SourceScanner::relativePath( $file );

			foreach ( FunctionCalls::in( $file ) as $call ) {
				if ( ! \in_array( $call['name'], self::FORBIDDEN, true ) ) {
					continue;
				}

				if ( $this->isAllowedCallSite( $relative, $call['name'] ) ) {
					continue;
				}

				$violations[] = $relative . ':' . $call['line'] . ' ' . $call['name'];
			}
		}

		self::assertSame(
			array(),
			$violations,
			"Free ships zero bytes to the front end (pro/ owns the challenge script):\n" . \implode( "\n", $violations )
		);
	}

	/**
	 * The single call site the skin is allowed, as `path => [function, …]` (ADR-243).
	 *
	 * @param string $relative Project-relative path.
	 * @param string $name     Function name.
	 * @return bool
	 */
	private function isAllowedCallSite( string $relative, string $name ): bool {
		if ( 'src/Platform/WordPress/Admin/AdminSkin.php' !== $relative ) {
			return false;
		}

		return \in_array( $name, array( 'wp_enqueue_style', 'wp_enqueue_script', 'wp_localize_script' ), true );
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
