<?php
/**
 * The verdict pill: one colour per engine action, shared by the log, scan and status screens.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

/**
 * Three screens printed the same four-line `las-pill--<action>` rule (ADR-243 palette). One home
 * keeps the colour grammar in step with `assets/admin.css` instead of three drifting copies.
 */
final class Pill {

	/**
	 * Actions that have a colour; anything else falls back to the neutral pill.
	 */
	private const ACTIONS = array( 'allow', 'review', 'block', 'challenge' );

	/**
	 * The verdict as escaped markup.
	 *
	 * @param string $action Raw action (`allow`, `review`, `block`, `challenge`).
	 * @param string $text   Already translated label, dry-run suffix included.
	 * @return string Escaped markup.
	 */
	public static function html( string $action, string $text ): string {
		$class = \in_array( $action, self::ACTIONS, true )
			? 'las-pill las-pill--' . $action
			: 'las-pill';

		return '<span class="' . \esc_attr( $class ) . '">' . \esc_html( $text ) . '</span>';
	}
}
