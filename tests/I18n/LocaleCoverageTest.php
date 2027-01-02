<?php
/**
 * Bundled catalogues: complete, placeholder-safe, and compiled (P7.6, ADR-110).
 *
 * @package AntiSpam\Tests\I18n
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\I18n;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Three ways a shipped translation rots, and each one is invisible on an English site:
 *
 * 1. a string is added and never translated — the user sees one English row in an otherwise Ukrainian
 *    screen;
 * 2. a placeholder is lost — `%score%` is printed literally, or an argument silently disappears;
 * 3. the `.po` is fixed and the `.mo` is not rebuilt — the translator's work never reaches anybody.
 *
 * The third is caught by `composer i18n:check` (a byte comparison); the first two are checked here.
 */
final class LocaleCoverageTest extends TestCase {

	/**
	 * Catalogues that ship with the plugin.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function catalogues(): array {
		$files = \glob( \dirname( __DIR__, 2 ) . '/languages/lean-antispam-*.po' );

		if ( ! \is_array( $files ) ) {
			$files = array();
		}
		$out = array();

		foreach ( $files as $file ) {
			$out[ \basename( $file ) ] = array( $file );
		}

		return $out;
	}

	/**
	 * Every catalogue translates every string of the template.
	 *
	 * @param string $path Catalogue.
	 * @return void
	 */
	#[DataProvider( 'catalogues' )]
	public function test_every_string_is_translated( string $path ): void {
		$template = $this->entries( $this->potPath() );
		$locale   = $this->entries( $path );
		$missing  = array();
		$empty    = array();

		foreach ( $template as $msgid => $unused ) {
			if ( '' === $msgid ) {
				continue;
			}

			if ( ! \array_key_exists( $msgid, $locale ) ) {
				$missing[] = $msgid;

				continue;
			}

			if ( '' === $locale[ $msgid ] ) {
				$empty[] = $msgid;
			}
		}

		self::assertSame( array(), $missing, \basename( $path ) . ' does not translate: ' . \implode( ' | ', \array_slice( $missing, 0, 5 ) ) );
		self::assertSame( array(), $empty, \basename( $path ) . ' leaves empty: ' . \implode( ' | ', \array_slice( $empty, 0, 5 ) ) );
	}

	/**
	 * Placeholders survive translation, or the screen shows `%score%` to a paying customer.
	 *
	 * @param string $path Catalogue.
	 * @return void
	 */
	#[DataProvider( 'catalogues' )]
	public function test_placeholders_are_preserved( string $path ): void {
		$locale = $this->entries( $path );
		$broken = array();

		foreach ( $locale as $msgid => $msgstr ) {
			if ( '' === $msgid || '' === $msgstr ) {
				continue;
			}

			$expected = $this->placeholders( $msgid );
			$actual   = $this->placeholders( $msgstr );

			if ( $expected !== $actual ) {
				$broken[] = $msgid . ' → ' . $msgstr;
			}
		}

		self::assertSame( array(), $broken, \basename( $path ) . ' breaks placeholders: ' . \implode( ' | ', \array_slice( $broken, 0, 3 ) ) );
	}

	/**
	 * A catalogue without its compiled twin does nothing at runtime.
	 *
	 * @param string $path Catalogue.
	 * @return void
	 */
	#[DataProvider( 'catalogues' )]
	public function test_every_catalogue_is_compiled( string $path ): void {
		$mo = \preg_replace( '/\.po$/', '.mo', $path );

		self::assertIsString( $mo );
		self::assertFileExists( $mo, 'run `composer i18n:compile` and commit the .mo' );
		self::assertGreaterThan( 1024, (int) \filesize( $mo ) );
	}

	/**
	 * Placeholder names used by one string.
	 *
	 * @param string $text Text.
	 * @return list<string>
	 */
	private function placeholders( string $text ): array {
		\preg_match_all( '/%([a-z][a-z0-9_]*)%/', $text, $matches );

		$names = \array_values( \array_unique( $matches[1] ) );
		\sort( $names );

		return $names;
	}

	/**
	 * Path of the template.
	 *
	 * @return string
	 */
	private function potPath(): string {
		return \dirname( __DIR__, 2 ) . '/languages/lean-antispam.pot';
	}

	/**
	 * Reads msgid => msgstr pairs out of a catalogue.
	 *
	 * @param string $path File.
	 * @return array<string,string>
	 */
	private function entries( string $path ): array {
		$raw = (string) \file_get_contents( $path );

		// `/\R/` would also split on NEL (0x85), the second byte of Cyrillic letters (U+0445 = 0xD1 0x85).
		$lines = \preg_split( '/\r\n|\r|\n/', $raw );

		if ( ! \is_array( $lines ) ) {
			$lines = array();
		}
		$entries = array();
		$current = null;
		$field   = '';

		foreach ( $lines as $line ) {
			if ( '' === $line || \str_starts_with( $line, '#' ) ) {
				$current = '' === $line ? null : $current;

				continue;
			}

			if ( \str_starts_with( $line, 'msgid "' ) ) {
				$current             = $this->unquote( \substr( $line, 6 ) );
				$field               = 'id';
				$entries[ $current ] = '';

				continue;
			}

			if ( \str_starts_with( $line, 'msgstr "' ) ) {
				$field = 'str';

				if ( null !== $current ) {
					$entries[ $current ] = $this->unquote( \substr( $line, 7 ) );
				}

				continue;
			}

			if ( \str_starts_with( $line, '"' ) && null !== $current ) {
				if ( 'str' === $field ) {
					$entries[ $current ] .= $this->unquote( $line );
				} else {
					$value = $entries[ $current ];
					unset( $entries[ $current ] );

					$current            .= $this->unquote( $line );
					$entries[ $current ] = $value;
				}
			}
		}

		return $entries;
	}

	/**
	 * Unquotes one catalogue line.
	 *
	 * @param string $text Text beginning with a quote.
	 * @return string
	 */
	private function unquote( string $text ): string {
		$text = \trim( $text );

		if ( \str_starts_with( $text, '"' ) ) {
			$text = \substr( $text, 1 );
		}

		if ( \str_ends_with( $text, '"' ) ) {
			$text = \substr( $text, 0, -1 );
		}

		return \strtr(
			$text,
			array(
				'\\n'  => "\n",
				'\\t'  => "\t",
				'\\"'  => '"',
				'\\\\' => '\\',
			)
		);
	}
}
