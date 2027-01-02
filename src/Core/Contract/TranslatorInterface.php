<?php
/**
 * Port: user-facing strings (Core never calls __() itself).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

/**
 * Keys are stable identifiers; the platform adapter maps them onto its translation API.
 */
interface TranslatorInterface {

	/**
	 * Translates a key.
	 *
	 * @param string               $key Translation key.
	 * @param array<string,scalar> $args Placeholder values.
	 * @return string
	 */
	public function t( string $key, array $args = array() ): string;
}
