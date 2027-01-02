<?php
/**
 * Runs the free scan from the admin (P7.3).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpScanSession;

/**
 * One POST = up to ten batches or fifteen seconds, whichever comes first, then a redirect back with
 * the cursor already advanced. No AJAX: the reply is a fresh page, so a timeout costs one click
 * instead of a stuck progress bar (and `tests/Arch/NoFrontendAssetsTest` stays satisfied).
 *
 * The scan writes only to the plugin's own table — no comment status, no user, no order — so this
 * route stays free and needs no plan gate; the *actions* are gated in the add-on (P7.3 session 2).
 */
final class ScanHandler {

	/**
	 * `admin-post.php` action.
	 */
	public const ACTION = 'antispam_scan';

	/**
	 * Nonce action and field name.
	 */
	public const NONCE = 'antispam_scan';

	/**
	 * Nonce field name.
	 */
	public const NONCE_FIELD = 'antispam_scan_nonce';

	/**
	 * Batches per request: ten keeps the worst case near one second even on a large site.
	 */
	private const MAX_BATCHES = 10;

	/**
	 * Wall-clock budget per request, in seconds. Shared hosts kill long admin requests before PHP
	 * does, so the loop stops itself first and lets the admin click again.
	 */
	private const TIME_BUDGET = 15;

	/**
	 * Builds the handler.
	 *
	 * @param WpScanSession       $session Scan cursor.
	 * @param WpRequestReader     $request Sanitised request values.
	 * @param TranslatorInterface $translator Translations.
	 */
	public function __construct(
		private readonly WpScanSession $session,
		private readonly WpRequestReader $request,
		private readonly TranslatorInterface $translator
	) {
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
	 * Advances the scan and redirects back to the screen.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html( $this->translator->t( 'settings.forbidden' ) ), '', array( 'response' => 403 ) );
		}

		\check_admin_referer( self::NONCE, self::NONCE_FIELD );

		$kind = HistoryKind::tryFrom( $this->request->postKey( 'antispam_scan_kind' ) ) ?? HistoryKind::Comment;

		if ( ! \in_array( $kind, $this->session->kinds(), true ) ) {
			$kind = HistoryKind::Comment;
		}

		if ( 'restart' === $this->request->postKey( 'antispam_scan_mode' ) ) {
			$this->session->restart( $kind );

			// No scan in this request: the button exists to clear the review list, and scanning the
			// first batch straight away would put the same rows back and make the click look ignored.
			$this->redirect();

			return;
		}

		$context  = $this->session->context();
		$deadline = \time() + self::TIME_BUDGET;
		$batches  = 0;

		do {
			$batch = $this->session->next( $context );
			++$batches;
		} while ( ! $batch->isLast() && $batches < self::MAX_BATCHES && \time() < $deadline );

		$this->redirect();
	}

	/**
	 * Back to the review screen.
	 *
	 * @return void
	 */
	private function redirect(): void {
		\wp_safe_redirect(
			\add_query_arg(
				array( 'page' => HistoryScanPage::PAGE ),
				\admin_url( 'admin.php' )
			)
		);

		// No `exit`: `tests/Arch/ErrorHandlingTest` forbids it, and `admin-post.php` ends the request.
	}
}
