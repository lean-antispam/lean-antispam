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

	/**
	 * Option holding the opt-in for the expiry reminder email: '1' when the site owner ticked the box.
	 * Never autoloaded, and off unless ticked (ADR-125).
	 */
	public const EXPIRY_EMAIL = 'antispam_license_expiry_email';

	/**
	 * Option holding the last reminder that was sent — a stamp of the key's expiry and the threshold, so
	 * one milestone is announced once (ADR-125). Never autoloaded.
	 */
	public const EXPIRY_NOTICE = 'antispam_license_expiry_notice';

	/**
	 * Option holding the last in-admin warning that was shown for the current key (ADR-125). Separate
	 * from `EXPIRY_NOTICE` on purpose: the notice is shown even when the email is off, and turning the
	 * email off must not make the screen repeat itself. Never autoloaded.
	 */
	public const EXPIRY_NOTICE_UI = 'antispam_license_notice';

	/**
	 * Option holding the last non-date licence event that was announced (revoked, unverifiable key,
	 * trial over, plan lost) — a stamp of the state, so one event is one banner (docs/PAID-NOTICES.md).
	 * Never autoloaded.
	 */
	public const STATE_NOTICE = 'antispam_license_state_notice';

	/**
	 * Option holding the stamp of the reminder `wp_mail()` refused, so the screen can say why no letter
	 * arrives (docs/PAID-NOTICES.md G9). Removed by the next reminder that does go out. Never autoloaded.
	 */
	public const MAIL_FAILED = 'antispam_license_mail_failed';
}
