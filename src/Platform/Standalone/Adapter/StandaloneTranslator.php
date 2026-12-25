<?php
/**
 * Translations for a host that brings its own catalogue: a key map, no global state.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\TranslatorInterface;

/**
 * The same `%name%` placeholders as the WordPress adapter, so Core keys are portable. A missing key
 * falls back to the key itself — never to an empty string, which would hide the defect in a form.
 */
final class StandaloneTranslator implements TranslatorInterface {

	/**
	 * Builds the translator.
	 *
	 * @param array<string,string> $strings Key => template.
	 */
	public function __construct( private readonly array $strings = array() ) {
	}

	/**
	 * Translates a key, substituting placeholders.
	 *
	 * @param string               $key Translation key.
	 * @param array<string,scalar> $args Placeholder values.
	 * @return string
	 */
	public function t( string $key, array $args = array() ): string {
		$template = $this->strings[ $key ] ?? $key;

		if ( array() === $args ) {
			return $template;
		}

		$replacements = array();

		foreach ( $args as $name => $value ) {
			$replacements[ '%' . $name . '%' ] = (string) $value;
		}

		return \strtr( $template, $replacements );
	}
}
