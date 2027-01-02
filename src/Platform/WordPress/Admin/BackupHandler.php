<?php
/**
 * The two buttons of the Data card that make "delete everything" reversible: download a backup, and
 * restore one (docs/WP-UI-PLAN.md U3.3; the file format lives in `Support\SiteBackup`).
 *
 * Both are `admin-post.php` routes with the same contract as `DataHandler`: capability first, then a
 * nonce of their own, before a single row is read or written. No feature gate — this is the owner's
 * own data, and a free site loses just as much when it presses delete.
 *
 * The export is a link, not a form: a download has to work with a click and without JavaScript. The
 * restore is a plain multipart form that redirects back with a flag, so it also works with scripts
 * off — a file upload is the one control the admin script deliberately does not touch.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Support\SiteBackup;
use AntiSpam\Shared\SystemClock;
use Psr\Clock\ClockInterface;

/**
 * `admin_post_` routes for downloading and restoring a site backup.
 */
final class BackupHandler {

	/**
	 * `admin_post.php` action that streams the backup.
	 */
	public const ACTION_EXPORT = 'antispam_backup_export';

	/**
	 * Nonce action of the download link.
	 */
	public const NONCE_EXPORT = 'antispam_backup_export';

	/**
	 * `admin_post.php` action that restores a backup.
	 */
	public const ACTION_RESTORE = 'antispam_backup_restore';

	/**
	 * Nonce action of the restore form.
	 */
	public const NONCE_RESTORE = 'antispam_backup_restore';

	/**
	 * Nonce field name, shared by both forms.
	 */
	public const NONCE_FIELD = 'antispam_backup_nonce';

	/**
	 * Field carrying the uploaded file.
	 */
	public const FILE_FIELD = 'antispam_backup_file';

	/**
	 * Query argument that switches the download to the copy saved before the last restore.
	 */
	public const SOURCE_FIELD = 'antispam_backup_source';

	/**
	 * Builds the handler.
	 *
	 * @param TranslatorInterface $translator Translations.
	 * @param WpRequestReader     $request Request reader.
	 * @param SiteBackup|null     $backup Snapshot and restore; a fresh one by default.
	 * @param ClockInterface|null $clock Injected clock.
	 * @param Entitlement|null    $entitlement What this install bought; the registry when omitted.
	 */
	public function __construct(
		private readonly TranslatorInterface $translator,
		private readonly WpRequestReader $request = new WpRequestReader(),
		private readonly ?SiteBackup $backup = null,
		private readonly ?ClockInterface $clock = null,
		private readonly ?Entitlement $entitlement = null
	) {
	}

	/**
	 * Attaches both routes.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'admin_post_' . self::ACTION_EXPORT, array( $this, 'handleExport' ) );
		\add_action( 'admin_post_' . self::ACTION_RESTORE, array( $this, 'handleRestore' ) );
	}

	/**
	 * Streams the backup, or the copy kept before the last restore.
	 *
	 * @return void
	 */
	public function handleExport(): void {
		$this->guard( self::NONCE_EXPORT );

		$backup = $this->backup ?? new SiteBackup();
		$data   = 'pre' === $this->request->queryValue( self::SOURCE_FIELD )
			? $backup->preRestore()
			: $backup->snapshot();

		if ( null === $data ) {
			\wp_die( \esc_html( $this->translator->t( 'statuspage.data.restore.pre_missing' ) ), '', array( 'response' => 404 ) );
		}

		$now = ( $this->clock ?? new SystemClock() )->now();

		// A plugin that already echoed something cannot be un-echoed; the download still has to work, so
		// headers are only set while that is still possible.
		if ( ! \headers_sent() ) {
			\nocache_headers();
			\header( 'Content-Type: application/json; charset=utf-8' );
			\header( 'Content-Disposition: attachment; filename="antispam-backup-' . $now->format( 'Y-m-d-His' ) . '.json"' );
			\header( 'X-Content-Type-Options: nosniff' );
		}

		echo \wp_json_encode( $data );
	}

	/**
	 * Restores an uploaded backup over the site's data, then goes back to the Data tab.
	 *
	 * @return void
	 */
	public function handleRestore(): void {
		$this->guard( self::NONCE_RESTORE );

		$file = $this->request->uploadedFile( self::FILE_FIELD );

		if ( null === $file || 0 !== $file['error'] ) {
			$this->redirect( 'restore_failed', 'upload' );

			return;
		}

		$decoded = \json_decode( $this->contents( $file['tmp'] ), true );
		$backup  = $this->backup ?? new SiteBackup();
		$result  = $backup->restore( \is_array( $decoded ) ? $decoded : array() );

		if ( ! $result['ok'] ) {
			$this->redirect( 'restore_failed', $backup->failure() );

			return;
		}

		$extra = array(
			'antispam_rows'    => (string) $result['rows'],
			'antispam_options' => (string) $result['options'],
		);

		// A file whose tables were cut at export time cannot bring those rows back; saying so is the
		// difference between a partial restore the owner knows about and one they discover later.
		if ( array() !== $result['truncated'] ) {
			$extra['antispam_truncated'] = '1';
		}

		$this->redirect( 'restored', '', $extra );
	}

	/**
	 * The uploaded file's bytes, empty when it cannot be read.
	 *
	 * @param string $path Temporary path of the upload.
	 * @return string
	 */
	private function contents( string $path ): string {
		if ( ! \is_readable( $path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- reading the upload PHP just put on disk; WP_Filesystem cannot read a temporary file portably.
		$raw = \file_get_contents( $path );

		return \is_string( $raw ) ? $raw : '';
	}

	/**
	 * Capability, then nonce — in that order, so a visitor without the capability learns nothing.
	 *
	 * @param string $action Nonce action.
	 * @return void
	 */
	private function guard( string $action ): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html( $this->translator->t( 'settings.forbidden' ) ), '', array( 'response' => 403 ) );
		}

		\check_admin_referer( $action, self::NONCE_FIELD );

		// The plan sells the file: the same feature as the log export (`LogRetentionExtended`), so one
		// tariff line covers "take your data out". Checked last, so a visitor learns nothing about the plan.
		$entitlement = $this->entitlement ?? EntitlementRegistry::provider()->entitlement();

		if ( ! ( new PlanMatrix() )->allows( $entitlement, Feature::LogRetentionExtended ) ) {
			\wp_die( \esc_html( $this->translator->t( 'statuspage.data.backup.locked' ) ), '', array( 'response' => 403 ) );
		}
	}

	/**
	 * Back to the Data tab with the flags the screen turns into a notice.
	 *
	 * @param string               $flag   `restored` or `restore_failed`.
	 * @param string               $reason Refusal code for a failed restore, empty otherwise.
	 * @param array<string,string> $extra  Extra query arguments (the counters of a restored file).
	 * @return void
	 */
	private function redirect( string $flag, string $reason = '', array $extra = array() ): void {
		$args = array(
			'page'          => StatusPage::PAGE,
			'antispam_data' => $flag,
		);

		if ( '' !== $reason ) {
			$args['antispam_reason'] = $reason;
		}

		\wp_safe_redirect( \add_query_arg( \array_merge( $args, $extra ), \admin_url( 'admin.php' ) ) );

		// No `exit`: `tests/Arch/ErrorHandlingTest` forbids it, and `admin-post.php` ends the request.
	}
}
