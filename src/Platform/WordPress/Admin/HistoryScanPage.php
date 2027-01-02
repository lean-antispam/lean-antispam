<?php
/**
 * The free review screen: what the scan found and why (P7.3).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpScanCandidateStore;
use AntiSpam\Platform\WordPress\Adapter\WpScanSession;
use AntiSpam\Platform\WordPress\Adapter\WpHistorySource;
use AntiSpam\Platform\WordPress\Support\CodeLabel;
use AntiSpam\Platform\WordPress\Support\Pill;

/**
 * Seeing your own history — which rows look like spam and why — is part of the base product (same
 * rule as the decision log, ADR-076). The *operation* (spam/trash/delete) is an add-on feature and
 * renders into `antispam_history_actions` below, so a free site never sees a dead button.
 *
 * No JavaScript and no AJAX on purpose: `tests/Arch/NoFrontendAssetsTest` forbids enqueued or inline
 * assets under `src/`, and a form post is what a shared host actually survives — each step is one
 * bounded batch, and the reply is a redirect back to this screen with the cursor already advanced.
 */
final class HistoryScanPage {

	/**
	 * Page slug.
	 */
	public const PAGE = 'antispam-history';

	/**
	 * Hook an add-on renders the cleanup actions into (empty in a catalog build).
	 */
	public const ACTIONS_HOOK = 'antispam_history_actions';

	/**
	 * Builds the screen.
	 *
	 * @param WpScanSession        $session Scan cursor.
	 * @param WpScanCandidateStore $candidates Candidate table.
	 * @param WpHistorySource      $source For the "of ~N" estimate.
	 * @param TranslatorInterface  $translator Translations.
	 * @param WpRequestReader|null $request Query reader; the WordPress one by default.
	 */
	public function __construct(
		private readonly WpScanSession $session,
		private readonly WpScanCandidateStore $candidates,
		private readonly WpHistorySource $source,
		private readonly TranslatorInterface $translator,
		private readonly ?WpRequestReader $request = null
	) {
	}

	/**
	 * Attaches the menu.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'admin_menu', array( $this, 'addPage' ), 20 );
	}

	/**
	 * Adds the page under Settings.
	 *
	 * @return void
	 */
	public function addPage(): void {
		\add_submenu_page(
			SettingsPage::PAGE,
			$this->translator->t( 'history.title' ),
			$this->translator->t( 'history.menu' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Renders progress, the scan form and the candidate table.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html( $this->translator->t( 'settings.forbidden' ) ), '', array( 'response' => 403 ) );
		}

		$state   = $this->session->state();
		$summary = $this->candidates->summary( $state['scan_id'] );
		$kind    = HistoryKind::tryFrom( $state['kind'] ) ?? HistoryKind::Comment;

		echo '<div class="wrap las-wrap">';
		echo '<div class="las-hero"><div>';
		echo '<h1 class="las-hero__title">' . \esc_html( $this->translator->t( 'history.title' ) ) . '</h1>';
		echo '<p class="las-hero__sub">' . \esc_html( $this->translator->t( 'history.intro' ) ) . '</p>';
		echo '</div></div>';

		echo '<p class="las-progress">'
			. \esc_html( $this->translator->t( 'history.progress', array( 'scanned' => (string) $state['scanned'] ) ) ) . ' '
			. \esc_html( $this->translator->t( 'history.total', array( 'total' => (string) $this->source->estimate( $kind ) ) ) ) . ' '
			. \esc_html( $this->translator->t( 'history.blocked', array( 'blocked' => (string) ( $summary['actions']['block'] ?? 0 ) ) ) )
			. '</p>';

		$this->form( $kind, $state['finished'] );

		// The add-on puts its cleanup buttons here; a free site renders nothing at all. Literal on
		// purpose, like the decision-log hooks: a constant would hide the contract from `grep`.
		\do_action( 'antispam_history_actions', $state['scan_id'] );

		$total = $summary['actionable'];
		$page  = \min( Pager::current( $this->request() ), Pager::pages( $total, WpScanCandidateStore::PER_PAGE ) );
		$rows  = $this->candidates->rows(
			$state['scan_id'],
			WpScanCandidateStore::PER_PAGE,
			Pager::offset( $page, WpScanCandidateStore::PER_PAGE )
		);

		if ( array() === $rows ) {
			// An empty queue means one of two things: the scan has not started, or it found nothing
			// this screen can act on — and the second must not send the admin to press "scan again".
			$message = $state['scanned'] > 0 ? 'history.none' : 'history.empty';

			echo '<p class="las-empty">' . \esc_html( $this->translator->t( $message ) ) . '</p></div>';

			return;
		}

		echo '<div class="las-table"><table class="widefat striped"><thead><tr>';

		foreach ( array( 'history.col.object', 'history.col.kind', 'history.col.action', 'history.col.score', 'history.col.reasons' ) as $column ) {
			echo '<th scope="col">' . \esc_html( $this->translator->t( $column ) ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $rows as $row ) {
			echo '<tr>';
			echo '<td>' . \esc_html( (string) ( $row['object_id'] ?? '' ) ) . '</td>';
			echo '<td>' . \esc_html( $this->kind( (string) ( $row['kind'] ?? '' ) ) ) . '</td>';
			// `Pill::html()` escapes both halves; `wp_kses_post()` makes that visible to the output sniffs.
			echo \wp_kses_post( '<td>' . Pill::html( (string) ( $row['action'] ?? '' ), $this->action( $row ) ) . '</td>' );
			echo '<td>' . \esc_html( (string) ( $row['score'] ?? '' ) ) . '</td>';
			echo '<td>' . \esc_html( $this->reasons( (string) ( $row['reasons'] ?? '' ) ) ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table></div>';

		Pager::render( self::PAGE, $page, $total, $this->translator, WpScanCandidateStore::PER_PAGE );

		echo '</div>';
	}

	/**
	 * The query reader, built once.
	 *
	 * @return WpRequestReader
	 */
	private function request(): WpRequestReader {
		return $this->request ?? new WpRequestReader();
	}

	/**
	 * The scan form: one batch, or a fresh scan.
	 *
	 * @param HistoryKind $kind Current history.
	 * @param bool        $finished Whether the last step reached the end.
	 * @return void
	 */
	private function form( HistoryKind $kind, bool $finished ): void {
		// No outcome flag on this redirect: a 2xx answer to our own `page=` URL is the success signal.
		echo '<form method="post" action="' . \esc_url( \admin_url( 'admin-post.php' ) ) . '"'
			. ' data-las-ajax data-las-ok="toast.scanned" data-las-error="toast.error">';
		echo '<input type="hidden" name="action" value="' . \esc_attr( ScanHandler::ACTION ) . '" />';
		echo '<input type="hidden" name="antispam_scan_kind" value="' . \esc_attr( $kind->value ) . '" />';

		\wp_nonce_field( ScanHandler::NONCE, ScanHandler::NONCE_FIELD, false );

		echo '<p>';

		if ( ! $finished ) {
			echo '<button type="submit" class="button button-primary" name="antispam_scan_mode" value="next">'
				. \esc_html( $this->translator->t( 'history.scan' ) ) . '</button> ';
		}

		echo '<button type="submit" class="button" name="antispam_scan_mode" value="restart">'
			. \esc_html( $this->translator->t( 'history.restart' ) ) . '</button>';

		echo '</p></form>';
	}

	/**
	 * The action cell, including the dry-run "would" when it differs.
	 *
	 * @param array<string,mixed> $row Candidate row.
	 * @return string
	 */
	private function action( array $row ): string {
		$action = CodeLabel::action( (string) ( $row['action'] ?? '' ), $this->translator );
		$would  = (string) ( $row['would_action'] ?? '' );

		return '' === $would ? $action : $action . ' (' . CodeLabel::action( $would, $this->translator ) . ')';
	}

	/**
	 * The entry-point cell, in words (`comment` → `Comment`).
	 *
	 * @param string $kind Stored kind.
	 * @return string
	 */
	private function kind( string $kind ): string {
		return CodeLabel::kind( $kind, $this->translator );
	}

	/**
	 * `keyword_score:40,tor_exit:30` → `Matching spam keywords 40, Sent through the Tor network 30`.
	 *
	 * @param string $raw Stored reasons.
	 * @return string
	 */
	private function reasons( string $raw ): string {
		$labels = array();

		foreach ( \explode( ',', $raw ) as $part ) {
			$part = \trim( $part );

			if ( '' === $part ) {
				continue;
			}

			$bits     = \explode( ':', $part );
			$code     = \trim( $bits[0] );
			$weight   = \trim( $bits[1] ?? '' );
			$label    = CodeLabel::reason( $code, $this->translator );
			$labels[] = '' === $weight ? $label : $label . ' ' . $weight;
		}

		return \implode( ', ', $labels );
	}
}
