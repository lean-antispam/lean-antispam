<?php
/**
 * Lean-AntiSpam → Status: the dashboard, and the "Data" tab beside it (docs/WP-UI-PLAN.md U5).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Cli\DecisionLogReaderInterface;
use AntiSpam\Platform\WordPress\Support\Pill;
use AntiSpam\Platform\WordPress\Support\PlanBadge;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;
use AntiSpam\Platform\WordPress\Support\SiteBackup;

/**
 * "Is everything fine?" and "what do you keep about my site?" are the two questions the settings form
 * could not answer without being edited. This screen answers both: the three blocks of U2, the last
 * twenty decisions, the tips that follow from those numbers, and — behind one anchor, not one more
 * menu item — everything the plugin stores and two buttons that act on it (delete, rollback).
 *
 * No JavaScript: the tabs are anchors, the confirm is a `data-confirm` attribute and the two actions
 * are `admin-post.php` routes checked by nonce and capability in `DataHandler`.
 */
final class StatusPage {

	/**
	 * Page slug.
	 */
	public const PAGE = 'antispam-status';

	/**
	 * Menu priority: **after** the settings submenu (which creates the parent menu at 9) and before
	 * the log/history pages (20). Registering earlier breaks the page: WordPress derives the page's
	 * hook name from the parent menu's hook, so a submenu registered before its parent lands in
	 * `$_registered_pages` under `admin_page_*` while access checks look for `<parent>_page_*` —
	 * `manage_options` users then get a 403 on a page that is right there in the menu.
	 *
	 * The "first entry" order is kept by the `$position = 0` passed to `add_submenu_page()`, not by
	 * the priority.
	 */
	public const MENU_PRIORITY = 10;

	/**
	 * Rows of the decision log shown on the dashboard.
	 */
	public const RECENT = 20;

	/**
	 * Builds the page.
	 *
	 * @param StatusSection               $status The three blocks of U2, rendered as they are.
	 * @param DecisionLogReaderInterface  $log Decision log reader.
	 * @param SettingsRepositoryInterface $settings Settings, for the dry-run flag.
	 * @param DataFactsInterface          $data What is stored on this site.
	 * @param TranslatorInterface         $translator Translations.
	 * @param WpRequestReader             $request Request reader, for the post-redirect flags.
	 * @param RetentionPolicy             $retention Retention ceiling, for the window.
	 * @param Entitlement|null            $entitlement What this install bought; the registry when omitted.
	 */
	public function __construct(
		private readonly StatusSection $status,
		private readonly DecisionLogReaderInterface $log,
		private readonly SettingsRepositoryInterface $settings,
		private readonly DataFactsInterface $data,
		private readonly TranslatorInterface $translator,
		private readonly WpRequestReader $request = new WpRequestReader(),
		private readonly RetentionPolicy $retention = new RetentionPolicy(),
		private readonly ?Entitlement $entitlement = null
	) {
	}

	/**
	 * Attaches the menu entry.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'admin_menu', array( $this, 'addPage' ), self::MENU_PRIORITY );
	}

	/**
	 * Adds the page under the plugin's own menu.
	 *
	 * @return void
	 */
	public function addPage(): void {
		\add_submenu_page(
			SettingsPage::PAGE,
			$this->translator->t( 'statuspage.title' ),
			$this->translator->t( 'statuspage.menu' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' ),
			0
		);
	}

	/**
	 * Renders both tabs.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html( $this->translator->t( 'settings.forbidden' ) ), '', array( 'response' => 403 ) );
		}

		echo '<div class="wrap las-wrap">';
		echo '<div class="las-hero"><div>';
		echo '<h1 class="las-hero__title">' . \esc_html( $this->translator->t( 'statuspage.title' ) ) . ' ';
		PlanBadge::render( PlanBadge::current(), $this->translator );
		echo '</h1>';
		echo '<p class="las-hero__sub">' . \esc_html( $this->translator->t( 'statuspage.what' ) ) . '</p>';
		echo '</div></div>';

		$this->flash();
		$this->tabs();

		echo '<div id="las-card-state" class="las-anchor">';
		$this->status->render();
		$this->recent();
		$this->tips();
		echo '</div>';

		echo '<div id="las-card-data" class="las-anchor">';
		$this->dataSection();
		echo '</div>';

		echo '</div>';
	}

	/**
	 * The messages the two actions leave behind.
	 *
	 * @return void
	 */
	private function flash(): void {
		$flag = $this->request->queryValue( 'antispam_data' );

		if ( 'restored' === $flag ) {
			echo '<div class="notice notice-success"><p>' . \esc_html(
				$this->translator->t(
					'statuspage.data.restored',
					array(
						'rows'    => (string) $this->request->queryInt( 'antispam_rows' ),
						'options' => (string) $this->request->queryInt( 'antispam_options' ),
					)
				)
			) . ( 1 === $this->request->queryInt( 'antispam_truncated' )
				? ' ' . \esc_html( $this->translator->t( 'statuspage.data.restored.truncated' ) )
				: '' )
			. '</p></div>';

			return;
		}

		if ( 'restore_failed' === $flag ) {
			echo '<div class="notice notice-error"><p>' . \esc_html(
				$this->translator->t(
					'statuspage.data.restore_failed',
					array( 'reason' => $this->translator->t( $this->reasonKey() ) )
				)
			) . '</p></div>';

			return;
		}

		$key = match ( $flag ) {
			'deleted'         => 'statuspage.data.deleted',
			'rolled_back'     => 'statuspage.data.rolled_back',
			'rollback_failed' => 'statuspage.data.rollback_failed',
			default           => '',
		};

		if ( '' === $key ) {
			return;
		}

		$type = 'rollback_failed' === $flag ? 'notice-error' : 'notice-success';

		echo '<div class="notice ' . \esc_attr( $type ) . '"><p>' . \esc_html( $this->translator->t( $key ) ) . '</p></div>';
	}

	/**
	 * The sentence behind a refused restore: a code from the upload is never printed as it is.
	 *
	 * @return string
	 */
	private function reasonKey(): string {
		$reason = $this->request->queryValue( 'antispam_reason' );

		return match ( $reason ) {
			'version' => 'statuspage.data.restore.version',
			'upload'  => 'statuspage.data.restore.upload',
			'invalid' => 'statuspage.data.restore.invalid',
			default   => 'statuspage.data.restore.invalid',
		};
	}

	/**
	 * The two tabs: anchors into the two halves of this page.
	 *
	 * @return void
	 */
	private function tabs(): void {
		$tabs = array(
			'state' => 'statuspage.tab.state',
			'data'  => 'statuspage.tab.data',
		);

		echo '<nav class="las-tabs" aria-label="' . \esc_attr( $this->translator->t( 'statuspage.tabs' ) ) . '">';

		foreach ( $tabs as $slug => $key ) {
			echo '<a href="#las-card-' . \esc_attr( $slug ) . '">' . \esc_html( $this->translator->t( $key ) ) . '</a>';
		}

		echo '</nav>';
	}

	/**
	 * The last twenty decisions, worded exactly like the "last decision" tile.
	 *
	 * @return void
	 */
	private function recent(): void {
		$rows = $this->log->recent( $this->status->window(), self::RECENT );

		echo '<section class="las-card">';
		echo '<h2 class="las-card__title">' . \esc_html( $this->translator->t( 'statuspage.recent.title' ) ) . '</h2>';

		if ( array() === $rows ) {
			echo '<p class="las-empty">' . \esc_html( $this->translator->t( 'status.now.none' ) ) . '</p>';
		} else {
			echo '<ul class="las-feed">';

			foreach ( $rows as $row ) {
				$parts = $this->status->decisionParts( $row );

				if ( '' === $parts['label'] && '' === $parts['when'] ) {
					// The section hands back a key for an empty decision, so the same wording
					// translates here too (docs/WP-UI-PLAN.md U5).
					echo '<li class="las-feed__item"><span class="las-feed__none">'
						. \esc_html( $this->translator->t( 'status.now.none' ) ) . '</span></li>';
					continue;
				}

				echo '<li class="las-feed__item">';

				if ( '' !== $parts['label'] ) {
					echo \wp_kses_post( Pill::html( $parts['action'], $parts['label'] ) );
				}

				if ( '' !== $parts['when'] ) {
					echo '<span class="las-feed__time">' . \esc_html( $parts['when'] ) . '</span>';
				}

				echo '</li>';
			}

			echo '</ul>';
		}

		echo '<p class="las-card__actions"><a class="button" href="'
			. \esc_url( \admin_url( 'admin.php?page=' . DecisionLogPage::PAGE ) ) . '">'
			. \esc_html( $this->translator->t( 'statuspage.recent.link' ) ) . '</a></p>';
		echo '</section>';
	}

	/**
	 * What follows from the numbers above: one tip, or a sentence saying there is nothing to do.
	 *
	 * @return void
	 */
	private function tips(): void {
		$tips = array();

		if ( $this->settings->get( SettingKey::DryRun )->asBool() ) {
			$activity = $this->status->activity();
			$would    = (int) ( $activity['status.w30.blocked'] ?? 0 );

			if ( $would > 0 ) {
				$tips[] = $this->translator->t( 'statuspage.tip.dry_run', array( 'count' => $would ) );
			}
		}

		echo '<section class="las-card">';
		echo '<h2 class="las-card__title">' . \esc_html( $this->translator->t( 'statuspage.tips.title' ) ) . '</h2>';
		echo '<ul class="description">';

		$lines = array() === $tips ? array( $this->translator->t( 'statuspage.tip.ok' ) ) : $tips;

		foreach ( $lines as $tip ) {
			echo '<li>' . \esc_html( $tip ) . '</li>';
		}

		echo '</ul>';
		echo '<p><a href="' . \esc_url( \admin_url( 'admin.php?page=' . SettingsPage::PAGE ) . '#las-card-defense' ) . '">'
			. \esc_html( $this->translator->t( 'statuspage.tip.link' ) ) . '</a></p>';
		echo '</section>';
	}

	/**
	 * The "Data" tab: everything stored, the dataset rollback and the delete-all button.
	 *
	 * @return void
	 */
	private function dataSection(): void {
		$facts  = $this->data->facts();
		$window = $this->retention->days( $this->settings->get( SettingKey::RetentionDays )->asInt() );
		$next   = $facts['next_purge'] > 0 ? \gmdate( 'Y-m-d H:i', $facts['next_purge'] ) : '—';

		echo '<section class="las-card">';
		echo '<h2 class="las-card__title">' . \esc_html( $this->translator->t( 'statuspage.data.title' ) ) . '</h2>';
		echo '<ul class="las-facts">';
		echo '<li>' . \esc_html(
			$this->translator->t(
				'statuspage.data.log',
				array(
					'rows' => $facts['rows'],
					'days' => $window,
					'next' => $next,
				)
			)
		) . '</li>';
		echo '<li>' . \esc_html( $this->translator->t( 'statuspage.data.suppressions', array( 'count' => $facts['suppressions'] ) ) ) . '</li>';
		echo '<li>' . \esc_html( $this->translator->t( 'statuspage.data.candidates', array( 'count' => $facts['candidates'] ) ) ) . '</li>';

		if ( null !== $facts['lists'] ) {
			echo '<li>' . \esc_html( $this->translator->t( 'statuspage.data.lists', array( 'count' => $facts['lists'] ) ) ) . '</li>';
		}

		echo '<li>' . \esc_html( $this->translator->t( 'statuspage.data.datasets', array( 'count' => \count( $facts['datasets'] ) ) ) ) . '</li>';
		echo '<li>' . \esc_html(
			$this->translator->t(
				'statuspage.data.telemetry',
				array( 'state' => $this->translator->t( $this->settings->get( SettingKey::TelemetryEnabled )->asBool() ? 'statuspage.data.on' : 'statuspage.data.off' ) )
			)
		) . '</li>';
		echo '</ul>';

		$this->rollbackForms( $facts['rollbacks'] );
		$this->backupForms();
		$this->deleteForm();

		echo '</section>';
	}

	/**
	 * Download and restore: the pair that makes the delete button reversible (docs/WP-UI-PLAN.md U3.3).
	 *
	 * The download is a nonce-signed link so a click works without JavaScript; the restore is a plain
	 * multipart form that posts to `admin-post.php` and comes back with a flag — a file input is the
	 * one control the admin script does not touch.
	 *
	 * @return void
	 */
	private function backupForms(): void {
		// The plan sells the file (ADR-267): a free site sees no control the handler would refuse.
		$entitlement = $this->entitlement ?? EntitlementRegistry::provider()->entitlement();

		if ( ! ( new PlanMatrix() )->allows( $entitlement, Feature::LogRetentionExtended ) ) {
			return;
		}

		echo '<h3>' . \esc_html( $this->translator->t( 'statuspage.data.backup.title' ) ) . '</h3>';
		echo '<p class="description">' . \esc_html( $this->translator->t( 'statuspage.data.backup.what' ) ) . '</p>';
		echo '<div class="las-backup">';
		echo '<p class="las-backup__export"><a class="button button-primary" href="' . \esc_url( $this->exportUrl() ) . '">'
			. \esc_html( $this->translator->t( 'statuspage.data.backup.export' ) ) . '</a></p>';

		if ( null !== ( new SiteBackup() )->preRestore() ) {
			echo '<p class="las-backup__pre"><a href="' . \esc_url( $this->exportUrl( true ) ) . '">'
				. \esc_html( $this->translator->t( 'statuspage.data.backup.export.pre' ) ) . '</a></p>';
		}

		echo '<form class="las-backup__restore" method="post" action="' . \esc_url( \admin_url( 'admin-post.php' ) ) . '" enctype="multipart/form-data">';
		echo '<input type="hidden" name="action" value="' . \esc_attr( BackupHandler::ACTION_RESTORE ) . '" />';
		\wp_nonce_field( BackupHandler::NONCE_RESTORE, BackupHandler::NONCE_FIELD );
		echo '<p class="description">' . \esc_html( $this->translator->t( 'statuspage.data.backup.restore.what' ) ) . '</p>';
		echo '<p class="las-file"><label class="las-file__label" for="antispam-backup-file">' . \esc_html( $this->translator->t( 'statuspage.data.backup.file' ) ) . '</label>'
			. '<input class="las-file__input" type="file" id="antispam-backup-file" name="' . \esc_attr( BackupHandler::FILE_FIELD ) . '" accept="application/json,.json" required /></p>';
		\submit_button( $this->translator->t( 'statuspage.data.backup.restore' ), 'secondary', 'antispam-backup-restore', false );
		echo '</form>';
		echo '</div>';
	}

	/**
	 * The signed download URL, for the current state or for the copy kept before the last restore.
	 *
	 * @param bool $pre True for the pre-restore copy.
	 * @return string
	 */
	private function exportUrl( bool $pre = false ): string {
		$url = \admin_url( 'admin-post.php?action=' . BackupHandler::ACTION_EXPORT );

		if ( $pre ) {
			$url = \add_query_arg( BackupHandler::SOURCE_FIELD, 'pre', $url );
		}

		return \wp_nonce_url( $url, BackupHandler::NONCE_EXPORT, BackupHandler::NONCE_FIELD );
	}

	/**
	 * One small form per dataset that still has a `.previous` copy — and none at all when there is
	 * nothing to roll back to (docs/WP-UI-PLAN.md U3.3: no dead buttons).
	 *
	 * @param list<string> $rollbacks Dataset files with a previous copy.
	 * @return void
	 */
	private function rollbackForms( array $rollbacks ): void {
		if ( array() === $rollbacks ) {
			return;
		}

		echo '<h3>' . \esc_html( $this->translator->t( 'statuspage.data.rollback.title' ) ) . '</h3>';

		foreach ( $rollbacks as $file ) {
			echo '<form method="post" action="' . \esc_url( \admin_url( 'admin-post.php' ) ) . '" class="las-rollback"'
				. ' data-las-ajax data-las-ok="toast.rolled" data-las-flag="antispam_data"'
				. ' data-las-value="rolled_back" data-las-error="toast.error">';
			echo '<input type="hidden" name="action" value="' . \esc_attr( DataHandler::ACTION_ROLLBACK ) . '" />';
			echo '<input type="hidden" name="antispam_dataset" value="' . \esc_attr( $file ) . '" />';
			\wp_nonce_field( DataHandler::NONCE_ROLLBACK, DataHandler::NONCE_ROLLBACK_FIELD );
			echo '<code>' . \esc_html( $file ) . '</code> ';
			\submit_button( $this->translator->t( 'statuspage.data.rollback' ), 'secondary', 'antispam-dataset-rollback', false );
			echo '</form>';
		}
	}

	/**
	 * The delete-all form: nonce, a confirm attribute and a sentence saying what is lost.
	 *
	 * @return void
	 */
	private function deleteForm(): void {
		echo '<h3>' . \esc_html( $this->translator->t( 'statuspage.data.delete.title' ) ) . '</h3>';
		echo '<p class="description">' . \esc_html( $this->translator->t( 'statuspage.data.delete.what' ) ) . '</p>';
		echo '<form method="post" action="' . \esc_url( \admin_url( 'admin-post.php' ) ) . '"'
			. ' data-las-ajax data-las-ok="toast.deleted" data-las-flag="antispam_data"'
			. ' data-las-value="deleted" data-las-error="toast.error"'
			. ' data-las-confirm="modal.delete.text">';
		echo '<input type="hidden" name="action" value="' . \esc_attr( DataHandler::ACTION_DELETE ) . '" />';
		\wp_nonce_field( DataHandler::NONCE_DELETE, DataHandler::NONCE_DELETE_FIELD );
		echo '<button type="submit" class="button button-link-delete" data-confirm="'
			. \esc_attr( $this->translator->t( 'statuspage.data.delete.confirm' ) ) . '">'
			. \esc_html( $this->translator->t( 'statuspage.data.delete' ) ) . '</button>';
		echo '</form>';
	}
}
