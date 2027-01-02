<?php
/**
 * The compiled catalogues themselves: readable, complete, and actually translated (P7.6, ADR-110).
 *
 * @package AntiSpam\Tests\I18n
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\I18n;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * `LocaleCoverageTest` reads the `.po` sources; this one reads the **binary** the site will load. It is
 * the only test that would catch a compiler bug — an offset table that is off by one byte, a charset
 * header left out, or a catalogue where every entry is present but empty. Python's gettext was used to
 * verify the same files by hand during development; this test is the version that runs in CI.
 */
final class MoCatalogueTest extends TestCase {

	/**
	 * Catalogues that ship with the plugin.
	 *
	 * @return array<string,array{0:string}>
	 */
	public static function catalogues(): array {
		$files = \glob( \dirname( __DIR__, 2 ) . '/languages/lean-antispam-*.mo' );

		if ( ! \is_array( $files ) ) {
			return array();
		}

		$out = array();

		foreach ( $files as $file ) {
			$out[ \basename( $file ) ] = array( $file );
		}

		return $out;
	}

	/**
	 * The binary is a valid gettext catalogue with a UTF-8 header.
	 *
	 * @param string $path Catalogue.
	 * @return void
	 */
	#[DataProvider( 'catalogues' )]
	public function test_the_binary_is_a_valid_catalogue( string $path ): void {
		$entries = $this->entries( $path );

		self::assertArrayHasKey( '', $entries, 'the header entry is required' );
		self::assertStringContainsString( 'charset=UTF-8', $entries[''] );
		self::assertGreaterThan( 100, \count( $entries ) );
	}

	/**
	 * Every translation is non-empty, valid UTF-8, and different from English somewhere.
	 *
	 * @param string $path Catalogue.
	 * @return void
	 */
	#[DataProvider( 'catalogues' )]
	public function test_every_entry_is_translated_text( string $path ): void {
		$entries = $this->entries( $path );
		$empty   = array();
		$invalid = array();

		foreach ( $entries as $msgid => $msgstr ) {
			if ( '' === $msgid ) {
				continue;
			}

			if ( '' === $msgstr ) {
				$empty[] = $msgid;

				continue;
			}

			if ( 1 !== \preg_match( '//u', $msgstr ) ) {
				$invalid[] = $msgid;
			}
		}

		self::assertSame( array(), $empty, \basename( $path ) . ': empty translations' );
		self::assertSame( array(), $invalid, \basename( $path ) . ': invalid UTF-8' );

		// A copy of the English source is not a translation; at least half the strings must differ.
		$translated = 0;

		foreach ( $entries as $msgid => $msgstr ) {
			if ( '' !== $msgid && $msgstr !== $msgid ) {
				++$translated;
			}
		}

		self::assertGreaterThan( (int) ( \count( $entries ) / 2 ), $translated, \basename( $path ) . ' looks untranslated' );
	}

	/**
	 * A spot check per locale: a string an owner actually reads is in their language.
	 *
	 * @param string $path Catalogue.
	 * @return void
	 */
	#[DataProvider( 'catalogues' )]
	public function test_a_known_string_is_translated( string $path ): void {
		$entries = $this->entries( $path );
		$locale  = \substr( \basename( $path ), \strlen( 'lean-antispam-' ), -3 );

		$expected = array(
			'uk'    => 'Зберегти зміни',
			'de_DE' => 'Änderungen speichern',
			'fr_FR' => 'Enregistrer les modifications',
			'es_ES' => 'Guardar cambios',
			'pt_BR' => 'Salvar alterações',
			'nl_NL' => 'Wijzigingen opslaan',
			'it_IT' => 'Salva le modifiche',
		);

		self::assertArrayHasKey( $locale, $expected, 'unknown bundled locale: ' . $locale );
		self::assertSame( $expected[ $locale ], $entries['Save changes'] ?? '' );
	}

	/**
	 * The reset control of the early-layer card speaks every shipped language: the four sentences the
	 * button, its explanation and the confirmation note print, read from the compiled catalogue the
	 * site really loads (docs/EARLY-POLICY-UI-PLAN.md P5).
	 *
	 * @param string $path Catalogue.
	 * @return void
	 */
	#[DataProvider( 'catalogues' )]
	public function test_the_early_reset_strings_are_translated( string $path ): void {
		$entries = $this->entries( $path );

		$sentences = array(
			'Reset to the plugin defaults…',
			'Removes route rules: %routes%, addresses: %ips%, bot markers: %bots%. The plugin defaults apply afterwards; git or wp antispam policy import can bring the document back.',
			'Yes, reset',
			'Reset: the plugin defaults are in effect now.',
		);

		foreach ( $sentences as $msgid ) {
			$translated = $entries[ $msgid ] ?? '';

			self::assertNotSame( '', $translated, \basename( $path ) . ' has no translation for: ' . $msgid );
			self::assertNotSame( $msgid, $translated, \basename( $path ) . ' still carries the English sentence: ' . $msgid );
		}

		foreach ( array( '%routes%', '%ips%', '%bots%' ) as $placeholder ) {
			self::assertStringContainsString(
				$placeholder,
				$entries[ $sentences[1] ] ?? '',
				\basename( $path ) . ' dropped ' . $placeholder . ' from the sentence with the counts'
			);
		}
	}

	/**
	 * Reads the catalogue binary into msgid => msgstr.
	 *
	 * @param string $path File.
	 * @return array<string,string>
	 */
	private function entries( string $path ): array {
		$raw = (string) \file_get_contents( $path );

		if ( \strlen( $raw ) < 28 ) {
			self::fail( 'catalogue too small: ' . $path );
		}

		$head = \unpack( 'Vmagic/Vrevision/Vcount/Voriginals/Vtranslations/Vhashsize/Vhashoffset', \substr( $raw, 0, 28 ) );

		self::assertIsArray( $head );
		self::assertSame( 0x950412de, $head['magic'], 'bad .mo magic in ' . $path );

		$out = array();

		for ( $index = 0; $index < (int) $head['count']; $index++ ) {
			$original   = $this->entry( $raw, (int) $head['originals'] + $index * 8 );
			$translated = $this->entry( $raw, (int) $head['translations'] + $index * 8 );

			$out[ $original ] = $translated;
		}

		return $out;
	}

	/**
	 * Reads one string out of a table.
	 *
	 * @param string $raw Binary.
	 * @param int    $offset Offset of the (length, offset) pair.
	 * @return string
	 */
	private function entry( string $raw, int $offset ): string {
		$pair = \unpack( 'Vlength/Voffset', \substr( $raw, $offset, 8 ) );

		if ( ! \is_array( $pair ) ) {
			return '';
		}

		return \substr( $raw, (int) $pair['offset'], (int) $pair['length'] );
	}
}
