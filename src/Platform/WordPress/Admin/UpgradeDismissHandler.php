<?php
/**
 * The "do not show this again" button of the upgrade notice (ADR-238).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Shared\SystemClock;

/**
 * A POST form, not a link: the action changes state, so it carries a nonce and checks the capability
 * in the same order as `ScanHandler::handle()`. No AJAX and no script — `NoFrontendAssetsTest` keeps
 * the front end clean and the admin needs no JavaScript for one button.
 */
final class UpgradeDismissHandler {

	/**
	 * `admin-post.php` action.
	 */
	public const ACTION = 'antispam_dismiss_upgrade';

	/**
	 * Nonce action.
	 */
	public const NONCE = 'antispam_dismiss_upgrade';

	/**
	 * Nonce field name.
	 */
	public const NONCE_FIELD = 'antispam_dismiss_upgrade_nonce';

	/**
	 * Builds the handler.
	 *
	 * @param TranslatorInterface $translator Translations.
	 */
	public function __construct( private readonly TranslatorInterface $translator ) {
	}

	/**
	 * Attaches the route.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'admin_post_' . self::ACTION, array( $this, 'handle' ) );
	}

	/**
	 * Records the dismissal for this release line and returns to the settings screen.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html( $this->translator->t( 'settings.forbidden' ) ), '', array( 'response' => 403 ) );
		}

		\check_admin_referer( self::NONCE, self::NONCE_FIELD );

		$state = \get_option( UpgradeNotice::OPTION, array() );
		$state = \is_array( $state ) ? $state : array();

		$shown = $state['shown_at'] ?? '';

		$state['dismissed'] = UpgradeNotice::generation();
		$state['shown_at']  = \is_scalar( $shown ) && '' !== (string) $shown
			? $shown
			: ( new SystemClock() )->now()->getTimestamp();

		\update_option( UpgradeNotice::OPTION, $state, false );

		\wp_safe_redirect( \admin_url( 'admin.php?page=' . SettingsPage::PAGE ) );

		// No `exit`: `tests/Arch/ErrorHandlingTest` forbids it, and `admin-post.php` ends the request.
	}
}
