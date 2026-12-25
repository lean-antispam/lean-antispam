<?php
/**
 * Option names the commercial half owns, kept where both plugins can read them (ADR-084).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

/**
 * The values did not change when the licence moved to the add-on (ADR-084): a site that already
 * activated a key keeps working, and `uninstall.php` in the free plugin still removes both rows even
 * though only the add-on ever writes them. Data, not behaviour — hence plain constants.
 */
final class LicenseOptions {

	/**
	 * Option holding the vendor-signed licence key. Never autoloaded.
	 */
	public const KEY = 'antispam_license_key';

	/**
	 * Option holding the trial start timestamp. Never autoloaded.
	 */
	public const TRIAL_STARTED = 'antispam_trial_started';
}
