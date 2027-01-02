<?php
/**
 * WordPress function shims for dev-only CLI benches that reach platform adapters without WordPress.
 *
 * Only what `WpRequestReader` calls. Nothing in `src/` or `pro/` may load this file — `bin/bench-early.php`
 * is its one consumer (tests get the same functions from Brain Monkey).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- WordPress's own function names, shimmed for a CLI bench.

if ( ! \function_exists( 'wp_unslash' ) ) {
	/**
	 * WordPress's unslashing.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	function wp_unslash( $value ) {
		return $value;
	}
}

if ( ! \function_exists( 'sanitize_text_field' ) ) {
	/**
	 * WordPress's text sanitising.
	 *
	 * @param string $value Raw text.
	 * @return string
	 */
	function sanitize_text_field( string $value ): string {
		return \trim( (string) \preg_replace( '/[\r\n\t]+/', ' ', $value ) );
	}
}

// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound
