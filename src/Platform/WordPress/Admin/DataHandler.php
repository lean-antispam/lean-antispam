<?php
/**
 * The two buttons of the "Data" tab: delete everything this plugin stored, or restore a dataset
 * (docs/WP-UI-PLAN.md U3.3, U3.4, U5).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\PlatformBootstrap;
use AntiSpam\Shared\DatasetUpdater;

/**
 * Both actions are `admin-post.php` routes, so each one checks `manage_options` and its own nonce
 * before touching anything — the same contract `ScanHandler` keeps, and the reason the delete button
 * needs no JavaScript to be safe.
 *
 * Delete is scoped to the current site (`uninstallSite()`), not the network: a button on one site's
 * screen must not wipe the other sites of a multisite. Rolling back a dataset needs a `.previous`
 * copy — a name that has none is refused, exactly like the CLI command.
 */
final class DataHandler {

	/**
	 * `admin-post.php` action that deletes the site's data.
	 */
	public const ACTION_DELETE = 'antispam_data_delete';

	/**
	 * Nonce action of the delete button.
	 */
	public const NONCE_DELETE = 'antispam_data_delete';

	/**
	 * Nonce field name of the delete button.
	 */
	public const NONCE_DELETE_FIELD = 'antispam_data_nonce';

	/**
	 * `admin-post.php` action that restores a dataset's previous copy.
	 */
	public const ACTION_ROLLBACK = 'antispam_dataset_rollback';

	/**
	 * Nonce action of the rollback button.
	 */
	public const NONCE_ROLLBACK = 'antispam_dataset_rollback';

	/**
	 * Nonce field name of the rollback button.
	 */
	public const NONCE_ROLLBACK_FIELD = 'antispam_dataset_nonce';

	/**
	 * Form field carrying the dataset file name.
	 */
	public const DATASET_FIELD = 'antispam_dataset';

	/**
	 * Builds the handler.
	 *
	 * @param TranslatorInterface $translator Translations.
	 * @param WpRequestReader     $request Request reader.
	 * @param DatasetUpdater|null $datasets Dataset files; resolved from the bootstrap by default.
	 */
	public function __construct(
		private readonly TranslatorInterface $translator,
		private readonly WpRequestReader $request = new WpRequestReader(),
		private readonly ?DatasetUpdater $datasets = null
	) {
	}

	/**
	 * Attaches both routes.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'admin_post_' . self::ACTION_DELETE, array( $this, 'handleDelete' ) );
		\add_action( 'admin_post_' . self::ACTION_ROLLBACK, array( $this, 'handleRollback' ) );
	}

	/**
	 * Deletes what this plugin stored on the current site and redirects back to the Data tab.
	 *
	 * @return void
	 */
	public function handleDelete(): void {
		$this->guard( self::NONCE_DELETE, self::NONCE_DELETE_FIELD );

		Installer::uninstallSite();

		$this->redirect( 'deleted' );
	}

	/**
	 * Restores the previous copy of one dataset file and redirects back to the Data tab.
	 *
	 * @return void
	 */
	public function handleRollback(): void {
		$this->guard( self::NONCE_ROLLBACK, self::NONCE_ROLLBACK_FIELD );

		$file    = $this->request->postString( self::DATASET_FIELD );
		$updater = $this->datasets ?? PlatformBootstrap::datasetUpdater();

		// A file name from the request is only usable when it names a file inside the datasets
		// directory that really has a `.previous` copy: no separators, no traversal, no invention.
		if ( '' === $file || \basename( $file ) !== $file || ! $updater->hasRollback( $file ) ) {
			$this->redirect( 'rollback_failed' );

			return;
		}

		$this->redirect( $updater->rollback( $file )->isErr() ? 'rollback_failed' : 'rolled_back' );
	}

	/**
	 * Capability, then nonce — in that order, so a visitor without the capability learns nothing about
	 * the nonce.
	 *
	 * @param string $action Nonce action.
	 * @param string $field  Nonce field name.
	 * @return void
	 */
	private function guard( string $action, string $field ): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html( $this->translator->t( 'settings.forbidden' ) ), '', array( 'response' => 403 ) );
		}

		\check_admin_referer( $action, $field );
	}

	/**
	 * Back to the Data tab with one flag the screen turns into a notice.
	 *
	 * @param string $flag `deleted`, `rolled_back` or `rollback_failed`.
	 * @return void
	 */
	private function redirect( string $flag ): void {
		\wp_safe_redirect(
			\add_query_arg(
				array(
					'page'          => StatusPage::PAGE,
					'antispam_data' => $flag,
				),
				\admin_url( 'admin.php' )
			)
		);

		// No `exit`: `tests/Arch/ErrorHandlingTest` forbids it, and `admin-post.php` ends the request.
	}
}
