<?php
/**
 * Catalogue gate for the WordPress adapter (docs/TESTING.md T4.4, plan S5 "security+privacy+i18n").
 *
 * @package AntiSpam\Tests\I18n
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\I18n;

use AntiSpam\Platform\WordPress\Support\TranslationKeys;
use AntiSpam\Tests\Support\AddonPresence;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The committed POT is the only translation source that ships, so it has to be complete and carry
 * our own text domain. `bin/release-check.sh` checks freshness, but only where WP-CLI exists; the
 * assertions below run in `composer ci` everywhere and catch a string that never reached the file.
 */
final class PotCoverageTest extends WordPressTestCase {

	/**
	 * A renamed plugin once shipped a POT with a foreign domain, which silently disables i18n.
	 *
	 * @return void
	 */
	public function test_catalogue_targets_our_text_domain(): void {
		$path = $this->potPath();

		self::assertFileExists( $path );

		$header = (string) \file_get_contents( $path );

		self::assertStringContainsString( 'X-Domain: lean-antispam', $header );
		self::assertStringContainsString( 'Content-Type: text/plain; charset=UTF-8', $header );
	}

	/**
	 * Every user-facing string must be extractable, not only present in the English fallback map.
	 *
	 * A missing entry is invisible in unit tests (Brain Monkey returns the first argument) and on a
	 * site without translations, but it does mean translators can never see the string.
	 *
	 * @return void
	 */
	public function test_every_fallback_string_is_in_the_catalogue(): void {
		$catalogue = $this->catalogue();
		$missing   = array();

		foreach ( TranslationKeys::all() as $key => $text ) {
			if ( ! \in_array( $text, $catalogue, true ) ) {
				$missing[] = $key . ' => "' . $text . '"';
			}
		}

		self::assertSame(
			array(),
			$missing,
			"Strings missing from languages/lean-antispam.pot (regenerate it):\n" . \implode( "\n", $missing )
		);
	}

	/**
	 * The catalogue must keep the plural-free, single-domain shape both readers below assume.
	 *
	 * @return void
	 */
	public function test_catalogue_is_not_empty(): void {
		self::assertGreaterThanOrEqual( 14, \count( $this->catalogue() ) );
	}

	/**
	 * The add-on shares our text domain, so its own strings must be in the same catalogue — a
	 * translator shipping the paid build needs them, and `wp i18n make-pot` already extracts them
	 * (docs/TESTING-FREE-PAID.md GAP-6).
	 *
	 * @return void
	 */
	public function test_addon_strings_are_in_the_catalogue(): void {
		if ( ! AddonPresence::available() ) {
			self::markTestSkipped( 'the paid add-on is not present: set ' . AddonPresence::ENV . ' to run this check (ADR-116)' );
		}

		$catalogue = $this->catalogue();
		$missing   = array();

		foreach ( $this->addonStrings() as $site => $text ) {
			if ( ! \in_array( $text, $catalogue, true ) ) {
				$missing[] = $site . ' => "' . $text . '"';
			}
		}

		self::assertSame(
			array(),
			$missing,
			"Add-on strings missing from languages/lean-antispam.pot (regenerate it):\n" . \implode( "\n", $missing )
		);
	}

	/**
	 * Every gettext literal under the add-on's tree, keyed by `file:line`.
	 *
	 * Only the shared text domain counts: a string with a foreign domain would never be loaded by
	 * WordPress for our plugin, which is the same defect the POT header check guards against.
	 *
	 * @return array<string,string>
	 */
	private function addonStrings(): array {
		$root = \defined( 'ANTISPAM_PRO_DIR' ) ? \constant( 'ANTISPAM_PRO_DIR' ) : '';
		$dir  = \rtrim( $root, '/' ) . '/src';

		if ( '' === $root || ! \is_dir( $dir ) ) {
			return array();
		}

		$strings = array();

		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( ! $file instanceof \SplFileInfo || 'php' !== \strtolower( $file->getExtension() ) ) {
				continue;
			}

			$lines = \file( $file->getPathname(), \FILE_IGNORE_NEW_LINES );

			if ( false === $lines ) {
				continue;
			}

			foreach ( $lines as $number => $line ) {
				$pattern = '/\\\\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\(\s*\'((?:[^\'\\\\]|\\\\.)*)\'\s*,\s*\'lean-antispam\'\s*\)/';

				if ( 1 !== \preg_match( $pattern, $line, $matches ) ) {
					continue;
				}

				$strings[ \basename( $file->getPathname() ) . ':' . ( $number + 1 ) ] = \stripcslashes( $matches[1] );
			}
		}

		return $strings;
	}

	/**
	 * Msgids of the committed POT, without the empty header entry and without plural forms.
	 *
	 * @return list<string>
	 */
	private function catalogue(): array {
		$lines = \file( $this->potPath(), \FILE_IGNORE_NEW_LINES );

		if ( false === $lines ) {
			self::fail( 'Cannot read ' . $this->potPath() );
		}

		$msgids     = array();
		$current    = '';
		$started    = false;
		$collecting = false;

		foreach ( $lines as $line ) {
			$line = \trim( $line );

			if ( 0 === \strpos( $line, 'msgid ' ) ) {
				if ( $started && '' !== $current ) {
					$msgids[] = $current;
				}

				$current    = self::unquote( \substr( $line, 6 ) );
				$started    = true;
				$collecting = true;
				continue;
			}

			if ( ! $collecting ) {
				continue;
			}

			// Continuation lines are bare quoted fragments; anything else ends the msgid.
			if ( '' !== $line && '"' === $line[0] ) {
				$current .= self::unquote( $line );
				continue;
			}

			$collecting = false;
		}

		if ( $started && '' !== $current ) {
			$msgids[] = $current;
		}

		return $msgids;
	}

	/**
	 * Decodes one quoted PO fragment, keeping C escapes (`\"`, `\\`, `\n`).
	 *
	 * @param string $fragment Fragment including its surrounding quotes.
	 * @return string
	 */
	private static function unquote( string $fragment ): string {
		$fragment = \trim( $fragment );

		if ( '' !== $fragment && '"' === $fragment[0] ) {
			$fragment = \substr( $fragment, 1 );
		}

		if ( '' !== $fragment && '"' === \substr( $fragment, -1 ) ) {
			$fragment = \substr( $fragment, 0, -1 );
		}

		return \stripcslashes( $fragment );
	}

	/**
	 * Absolute path of the committed catalogue.
	 *
	 * @return string
	 */
	private function potPath(): string {
		return \dirname( __DIR__, 2 ) . '/languages/lean-antispam.pot';
	}
}
