<?php
/**
 * How long the decision log may be kept — the free window, and the seam that lets an add-on raise it.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

/**
 * Free keeps the 30 days it always had. The paid ceiling (`log_retention_extended`, ADR-075) moved to
 * the add-on that sells it, so this class no longer knows a feature or a plan: it publishes
 * `antispam_retention_days` and clamps whatever comes back (ADR-086).
 *
 * The clamp is not decoration. A filter is third-party code: without it, one bad callback could keep
 * every visitor hash forever, which is the exact promise the privacy section of the readme makes
 * about not doing (ADR-009).
 */
final class RetentionPolicy {

	/**
	 * Days every plan keeps — and the floor no answer may go below.
	 */
	public const FREE_DAYS = 30;

	/**
	 * Hard ceiling for any answer: ten years. Above that a "retention window" is a way to keep
	 * everything on a shared host and call it a setting.
	 */
	public const MAX_DAYS = 3650;

	/**
	 * Highest number of days this install may keep.
	 *
	 * @return int Between FREE_DAYS and MAX_DAYS.
	 */
	public function ceiling(): int {
		$days = \apply_filters( 'antispam_retention_days', self::FREE_DAYS );

		if ( ! \is_numeric( $days ) ) {
			return self::FREE_DAYS;
		}

		return \max( self::FREE_DAYS, \min( self::MAX_DAYS, (int) $days ) );
	}

	/**
	 * Days to keep, after applying the ceiling to whatever the site configured.
	 *
	 * @param int $configured Stored `retention_days`.
	 * @return int At least 1, at most the ceiling.
	 */
	public function days( int $configured ): int {
		return \max( 1, \min( $configured, $this->ceiling() ) );
	}
}
