<?php
/**
 * WordPress translations through the plugin text domain.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Platform\WordPress\Support\TranslationKeys;

/**
 * The only place where Core keys meet WordPress i18n functions.
 */
final class WpTranslator implements TranslatorInterface {

	/**
	 * Builds the translator.
	 *
	 * @param string $textDomain Plugin text domain (equals the plugin slug).
	 */
	public function __construct( private readonly string $textDomain = 'lean-antispam' ) {
	}

	/**
	 * Translates a key, substituting placeholders.
	 *
	 * @param string               $key Translation key.
	 * @param array<string,scalar> $args Placeholder values.
	 * @return string
	 */
	public function t( string $key, array $args = array() ): string {
		// The catalogue translates **sentences**, not keys (ADR-110): the POT is generated from the
		// English fallbacks in Support\TranslationKeys, so a `.po` produced from that POT has to be
		// looked up by the sentence. Translating the key first made every shipped catalogue dead weight.
		$english = TranslationKeys::default( $key );

		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText,WordPress.WP.I18n.NonSingularStringLiteralDomain -- the extractable list lives in Support\TranslationKeys; translators must see sentences, not keys.
		$translated = \__( $english, $this->textDomain );

		if ( array() === $args ) {
			return $translated;
		}

		$replacements = array();

		foreach ( $args as $name => $value ) {
			$replacements[ '%' . $name . '%' ] = (string) $value;
		}

		return \strtr( $translated, $replacements );
	}
}
