<?php
/**
 * The admin skin is one stylesheet on our own screens — and nothing else (ADR-243, re-reads ADR-177).
 *
 * @package AntiSpam\Tests\Arch
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Arch;

use AntiSpam\Platform\WordPress\Admin\AdminSkin;
use AntiSpam\Tests\Arch\Support\FunctionCalls;
use AntiSpam\Tests\Arch\Support\SourceScanner;
use PHPUnit\Framework\TestCase;

/**
 * ADR-177 refused an asset when the asset was a menu hack. The skin is allowed back under hard
 * conditions, stated in ADR-243 and ADR-263 and enforced here: one `wp_enqueue_style` call site, one
 * `wp_enqueue_script` and one `wp_localize_script` call site (both in AdminSkin), the admin hook, a
 * screen whitelist, no inline style, and a stylesheet whose every rule is scoped to `.las-*` (core
 * markup stays core markup, and no other plugin's screen is affected).
 */
final class AdminAssetsTest extends TestCase {

	/**
	 * The one file allowed to enqueue, and the one function it may call.
	 */
	private const SKIN_FILE = 'src/Platform/WordPress/Admin/AdminSkin.php';

	/**
	 * Everything that would add a file or a fragment, in admin or on the front end.
	 *
	 * @var list<string>
	 */
	private const FORBIDDEN = array(
		'wp_register_script',
		'wp_register_style',
		'wp_add_inline_script',
		'wp_add_inline_style',
		'wp_print_scripts',
		'wp_print_styles',
	);

	/**
	 * One call site, one function — and it lives in AdminSkin.
	 *
	 * @return void
	 */
	public function test_the_skin_is_the_only_place_that_enqueues(): void {
		$sites = array();

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			foreach ( FunctionCalls::in( $file ) as $call ) {
				if ( 'wp_enqueue_style' === $call['name'] ) {
					$sites[] = SourceScanner::relativePath( $file ) . ':' . $call['line'];
				}
			}
		}

		self::assertCount( 1, $sites, 'Exactly one stylesheet call site in src/: ' . \implode( ', ', $sites ) );
		self::assertStringStartsWith( self::SKIN_FILE . ':', $sites[0] );
	}

	/**
	 * The one script and its one localized payload, both in AdminSkin, nowhere else (ADR-263).
	 *
	 * @return void
	 */
	public function test_the_script_is_enqueued_once_and_only_in_the_skin(): void {
		$sites = array();

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			foreach ( FunctionCalls::in( $file ) as $call ) {
				if ( \in_array( $call['name'], array( 'wp_enqueue_script', 'wp_localize_script' ), true ) ) {
					$sites[ $call['name'] ][] = SourceScanner::relativePath( $file ) . ':' . $call['line'];
				}
			}
		}

		foreach ( array( 'wp_enqueue_script', 'wp_localize_script' ) as $function ) {
			$found = $sites[ $function ] ?? array();

			self::assertCount( 1, $found, 'Exactly one ' . $function . ' call site in src/: ' . \implode( ', ', $found ) );
			self::assertStringStartsWith( self::SKIN_FILE . ':', $found[0] );
		}
	}

	/**
	 * No registration, no inline fragment anywhere in the free build.
	 *
	 * @return void
	 */
	public function test_the_free_build_enqueues_no_script_and_no_inline_style(): void {
		$violations = array();

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			$relative = SourceScanner::relativePath( $file );

			foreach ( FunctionCalls::in( $file ) as $call ) {
				if ( \in_array( $call['name'], self::FORBIDDEN, true ) ) {
					$violations[] = $relative . ':' . $call['line'] . ' ' . $call['name'];
				}
			}
		}

		self::assertSame( array(), $violations, \implode( "\n", $violations ) );
	}

	/**
	 * The hook is the admin one: the skin must never reach a visitor's page.
	 *
	 * @return void
	 */
	public function test_the_skin_hooks_the_admin_only(): void {
		$skin = SourceScanner::codeWithoutComments( SourceScanner::read( SourceScanner::projectRoot() . '/' . self::SKIN_FILE ) );

		self::assertStringContainsString( 'admin_enqueue_scripts', $skin );
		self::assertStringNotContainsString( "'wp_enqueue_scripts'", $skin, 'the front-end hook would ship the skin to every visitor' );

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			$code = SourceScanner::codeWithoutComments( SourceScanner::read( $file ) );

			self::assertStringNotContainsString(
				"'wp_enqueue_scripts'",
				$code,
				SourceScanner::relativePath( $file ) . ' hooks the front-end asset action'
			);
		}
	}

	/**
	 * The whitelist is ours and only ours: our top-level page and its submenus.
	 *
	 * The submenu ids below are the ones WordPress really builds — `sanitize_title( menu title )`
	 * plus `_page_` plus the page slug — which is why the skin keys on the slug after `_page_`
	 * instead of on a title-derived prefix (the first manual run found the submenu screens loading
	 * no stylesheet at all, because the title is translated).
	 *
	 * @return void
	 */
	public function test_the_screen_whitelist_covers_our_screens_and_nothing_else(): void {
		self::assertTrue( AdminSkin::ownsScreen( 'toplevel_page_antispam' ) );
		self::assertTrue( AdminSkin::ownsScreen( 'lean-antispam_page_antispam' ) );
		self::assertTrue( AdminSkin::ownsScreen( 'lean-antispam_page_antispam-log' ) );
		self::assertTrue( AdminSkin::ownsScreen( 'lean-antispam_page_antispam-history' ) );
		self::assertTrue( AdminSkin::ownsScreen( 'lean-antispam_page_antispam-lists' ), 'the add-on screen inherits the skin' );
		self::assertTrue(
			AdminSkin::ownsScreen( 'перекладений-бренд_page_antispam-log' ),
			'a translated menu title must not cost the submenu screens their stylesheet'
		);

		foreach ( array( 'dashboard', 'edit-post', 'plugins', 'options-general', 'antispam_other', 'toplevel_page_other', 'wpcf7_page_wpcf7' ) as $foreign ) {
			self::assertFalse( AdminSkin::ownsScreen( $foreign ), $foreign . ' is not our screen' );
		}
	}

	/**
	 * A new screen cannot ship without the skin: every `PAGE` constant of an admin screen is in the
	 * whitelist.
	 *
	 * @return void
	 */
	public function test_every_admin_screen_slug_is_in_the_whitelist(): void {
		$files = \array_merge(
			SourceScanner::phpFiles( 'src/Platform/WordPress/Admin' ),
			SourceScanner::phpFiles( 'pro/src' )
		);

		$slugs = array();

		foreach ( $files as $file ) {
			$code = SourceScanner::read( $file );

			if ( 1 !== \preg_match_all( "/const PAGE\s*=\s*'([a-z0-9_-]+)';/", $code, $matches ) ) {
				continue;
			}

			$slugs[ SourceScanner::relativePath( $file ) ] = $matches[1][0];
		}

		self::assertNotEmpty( $slugs, 'the screens must declare their PAGE constant' );

		foreach ( $slugs as $file => $slug ) {
			self::assertContains( $slug, AdminSkin::SCREEN_SLUGS, $file . ' declares page slug "' . $slug . '" which the skin does not cover' );
		}
	}

	/**
	 * The script ships, is not a stub, and pulls nothing from anywhere (ADR-263).
	 *
	 * @return void
	 */
	public function test_the_script_exists_and_is_self_contained(): void {
		$path = SourceScanner::projectRoot() . '/assets/admin.js';

		self::assertFileExists( $path );

		$js = SourceScanner::read( $path );

		self::assertGreaterThan( 2000, \strlen( $js ), 'assets/admin.js is a real script, not a placeholder' );
		self::assertStringNotContainsString( 'http://', $js );
		self::assertStringNotContainsString( 'https://', $js );
		self::assertStringNotContainsString( 'eval(', $js );
		self::assertStringContainsString( 'data-las-ajax', $js );
	}

	/**
	 * The stylesheet ships, is not a stub, and pulls nothing from anywhere.
	 *
	 * @return void
	 */
	public function test_the_stylesheet_exists_and_is_self_contained(): void {
		$path = SourceScanner::projectRoot() . '/assets/admin.css';

		self::assertFileExists( $path );

		$css = SourceScanner::read( $path );

		self::assertGreaterThan( 2000, \strlen( $css ), 'assets/admin.css is a real skin, not a placeholder' );
		self::assertStringNotContainsString( '@import', $css );
		self::assertStringNotContainsString( 'http://', $css );
		self::assertStringNotContainsString( 'https://', $css );
		self::assertStringNotContainsString( 'url(', $css, 'no web fonts and no images: the admin must not call out' );
	}

	/**
	 * Every rule is scoped: `.las-*` selectors, and `:root` carrying custom properties only.
	 *
	 * This is the safety property of the whole feature. A rule on `body`, `.wrap` or `#adminmenu`
	 * would restyle screens this plugin does not own, and a rule on core classes (`form-table`,
	 * `widefat`, `.card`) would brake on the next WordPress release.
	 *
	 * @return void
	 */
	public function test_every_selector_is_scoped(): void {
		$css = $this->withoutComments( SourceScanner::read( SourceScanner::projectRoot() . '/assets/admin.css' ) );

		\preg_match_all( '/^\s*([^{}@]+)\{/m', $css, $matches );

		self::assertNotEmpty( $matches[1], 'the stylesheet must contain rules' );

		$violations = array();

		foreach ( $matches[1] as $group ) {
			foreach ( \explode( ',', $group ) as $selector ) {
				$selector = \trim( $selector );

				if ( ':root' === $selector || \str_starts_with( $selector, '.las-' ) ) {
					continue;
				}

				$violations[] = $selector;
			}
		}

		self::assertSame(
			array(),
			$violations,
			"Rules outside .las-* (ADR-243):\n" . \implode( "\n", $violations )
		);
	}

	/**
	 * `:root` holds tokens only, and the cabinet accent is the one WordPress paints its controls with.
	 *
	 * @return void
	 */
	public function test_the_root_block_only_declares_tokens_in_the_cabinet_palette(): void {
		$css = $this->withoutComments( SourceScanner::read( SourceScanner::projectRoot() . '/assets/admin.css' ) );

		self::assertSame( 1, \preg_match( '/:root\s*\{(.*?)\}/s', $css, $block ), ':root block must exist' );

		$root = \is_string( $block[1] ?? null ) ? $block[1] : '';

		foreach ( \explode( "\n", $root ) as $line ) {
			$line = \trim( $line );

			if ( '' === $line ) {
				continue;
			}

			self::assertSame( 1, \preg_match( '/^--[a-z0-9-]+\s*:/i', $line ), ':root may only declare custom properties, got: ' . $line );
		}

		self::assertStringContainsString( '--wp-admin-theme-color: #0b5fb0;', $root );
		self::assertStringContainsString( '--accent: #0b5fb0;', $root );
		self::assertStringContainsString( '--radius: 10px;', $root );
	}

	/**
	 * No rule paints its text the same colour as its own background.
	 *
	 * A `.button` rule that colours the label in the accent, sitting in the same file as a
	 * `.button-primary` rule that fills with the accent, is invisible on a primary button — which is
	 * exactly what the first manual run found. The check is generic: same value, same rule, no text.
	 *
	 * @return void
	 */
	public function test_no_rule_hides_its_own_text(): void {
		$css = $this->withoutComments( SourceScanner::read( SourceScanner::projectRoot() . '/assets/admin.css' ) );

		\preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $blocks, \PREG_SET_ORDER );

		self::assertNotEmpty( $blocks, 'the stylesheet must contain rules' );

		$violations = array();

		foreach ( $blocks as $block ) {
			$selector = \trim( $block[1] );

			if ( \str_starts_with( $selector, '@' ) ) {
				continue;
			}

			$text   = $this->declaration( $block[2], 'color' );
			$ground = $this->declaration( $block[2], 'background' ) ?? $this->declaration( $block[2], 'background-color' );

			if ( null !== $text && null !== $ground && $text === $ground ) {
				$violations[] = $selector . ' → color and background are both ' . $text;
			}
		}

		self::assertSame( array(), $violations, \implode( "\n", $violations ) );
	}

	/**
	 * One declaration's value, or null when the block does not declare it.
	 *
	 * @param string $body      Declarations between the braces.
	 * @param string $property  Property name.
	 * @return string|null
	 */
	private function declaration( string $body, string $property ): ?string {
		$pattern = '/(?:^|;)\s*' . \preg_quote( $property, '/' ) . '\s*:\s*([^;]+)/';

		if ( 1 !== \preg_match( $pattern, $body, $match ) ) {
			return null;
		}

		return \strtolower( \trim( $match[1] ) );
	}

	/**
	 * The shared `.button` rule must not colour the label.
	 *
	 * That rule matches `button-primary` too, and a later `.button` declaration beats an earlier
	 * `.button-primary` one at the same specificity — the first manual run found the primary button
	 * filled with the accent and its label the accent colour as well, i.e. invisible.
	 *
	 * @return void
	 */
	public function test_the_shared_button_rule_does_not_colour_its_label(): void {
		$css = $this->withoutComments( SourceScanner::read( SourceScanner::projectRoot() . '/assets/admin.css' ) );

		\preg_match_all( '/([^{}]+)\{([^{}]*)\}/', $css, $blocks, \PREG_SET_ORDER );

		$violations = array();

		foreach ( $blocks as $block ) {
			if ( null === $this->declaration( $block[2], 'color' ) ) {
				continue;
			}

			foreach ( \explode( ',', $block[1] ) as $selector ) {
				$selector = \trim( $selector );

				if ( \str_ends_with( $selector, '.button' ) ) {
					$violations[] = $selector . ' declares color; it also matches .button-primary';
				}
			}
		}

		self::assertSame( array(), $violations, \implode( "\n", $violations ) );
	}

	/**
	 * The text tokens meet WCAG AA (4.5:1) on the surfaces the skin paints them on.
	 *
	 * The cabinet's `--ink-faint` (#667a8c) is 4.44:1 on white — axe failed the settings screen for
	 * it, so the plugin's copy of the token is one step darker and this check keeps it there.
	 *
	 * @return void
	 */
	public function test_the_text_tokens_are_readable(): void {
		$css = $this->withoutComments( SourceScanner::read( SourceScanner::projectRoot() . '/assets/admin.css' ) );

		self::assertSame( 1, \preg_match( '/:root\s*\{(.*?)\}/s', $css, $block ), ':root block must exist' );

		\preg_match_all( '/--([a-z0-9-]+)\s*:\s*(#[0-9a-f]{6})\s*;/i', \is_string( $block[1] ?? null ) ? $block[1] : '', $tokens, \PREG_SET_ORDER );

		$colours = array();

		foreach ( $tokens as $token ) {
			$colours[ $token[1] ] = $token[2];
		}

		foreach ( array( 'surface', 'surface-alt' ) as $ground ) {
			self::assertArrayHasKey( $ground, $colours );

			foreach ( array( 'ink', 'ink-soft', 'ink-faint', 'accent', 'ok', 'bad' ) as $text ) {
				self::assertArrayHasKey( $text, $colours );
				self::assertGreaterThanOrEqual(
					4.5,
					$this->contrast( $colours[ $text ], $colours[ $ground ] ),
					$text . ' on ' . $ground . ' is below AA'
				);
			}
		}
	}

	/**
	 * WCAG contrast ratio between two `#rrggbb` colours.
	 *
	 * @param string $first  Colour.
	 * @param string $second Colour.
	 * @return float
	 */
	private function contrast( string $first, string $second ): float {
		$high = $this->luminance( $first );
		$low  = $this->luminance( $second );

		if ( $low > $high ) {
			$swap = $high;
			$high = $low;
			$low  = $swap;
		}

		return ( $high + 0.05 ) / ( $low + 0.05 );
	}

	/**
	 * Relative luminance of a `#rrggbb` colour.
	 *
	 * @param string $colour Colour.
	 * @return float
	 */
	private function luminance( string $colour ): float {
		$value = \hexdec( \substr( $colour, 1 ) );
		$parts = array(
			( $value >> 16 ) & 0xFF,
			( $value >> 8 ) & 0xFF,
			$value & 0xFF,
		);

		$linear = \array_map(
			static function ( int $channel ): float {
				$ratio = $channel / 255;

				return $ratio <= 0.04045 ? $ratio / 12.92 : ( ( $ratio + 0.055 ) / 1.055 ) ** 2.4;
			},
			$parts
		);

		return 0.2126 * $linear[0] + 0.7152 * $linear[1] + 0.0722 * $linear[2];
	}

	/**
	 * The four verdict colours the screens actually print exist in the stylesheet.
	 *
	 * @return void
	 */
	public function test_the_verdict_pills_exist(): void {
		$css = SourceScanner::read( SourceScanner::projectRoot() . '/assets/admin.css' );

		foreach ( array( 'allow', 'review', 'block', 'challenge' ) as $action ) {
			self::assertStringContainsString( '.las-pill--' . $action, $css );
		}
	}

	/**
	 * The reset control of the early-layer card is painted by the skin (docs/EARLY-POLICY-UI-PLAN.md
	 * P5): the disclosure, the warning-styled button, and a hover state that keeps the label readable
	 * (white on `--bad` on one rule, so the pair cannot drift apart).
	 *
	 * @return void
	 */
	public function test_the_danger_reset_control_is_styled(): void {
		$css = $this->withoutComments( SourceScanner::read( SourceScanner::projectRoot() . '/assets/admin.css' ) );

		self::assertSame( 1, \preg_match( '/^\.las-danger\s*\{/m', $css ), 'the disclosure block is styled' );
		self::assertSame( 1, \preg_match( '/^\.las-danger summary\s*\{[^}]*var\(--bad\)/m', $css ), 'the summary is the warning colour' );
		self::assertSame(
			1,
			\preg_match( '/^\.las-wrap \.button\.las-danger__button\s*\{[^}]*var\(--bad\)/m', $css ),
			'the button carries the warning colour'
		);
		self::assertSame(
			1,
			\preg_match( '/\.las-danger__button:hover,\s*\.las-wrap \.button\.las-danger__button:focus\s*\{([^}]*)\}/s', $css, $hover ),
			'the hover state is styled'
		);
		self::assertStringContainsString( 'background: var(--bad)', $hover[1] ?? '' );
		self::assertStringContainsString( 'color: #ffffff', $hover[1] ?? '', 'the label stays white on the warning background' );
	}

	/**
	 * CSS with comments stripped, so a commented-out rule cannot pass for a scoped one.
	 *
	 * @param string $css Raw stylesheet.
	 * @return string
	 */
	private function withoutComments( string $css ): string {
		return (string) \preg_replace( '#/\*.*?\*/#s', '', $css );
	}
}
