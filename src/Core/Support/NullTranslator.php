<?php
/**
 * Translator that returns the key itself.
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Contract\TranslatorInterface;

/**
 * Core never translates user-facing strings itself; adapters inject a real translator.
 */
final class NullTranslator implements TranslatorInterface {

	/**
	 * Returns the key unchanged.
	 *
	 * @param string               $key Translation key.
	 * @param array<string,scalar> $args Placeholder values (ignored).
	 * @return string
	 */
	public function t( string $key, array $args = array() ): string {
		unset( $args );

		return $key;
	}
}
