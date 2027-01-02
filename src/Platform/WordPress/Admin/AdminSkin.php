<?php
/**
 * Admin skin: one stylesheet and one small script, on our screens only (ADR-243, ADR-263, re-reads ADR-177).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;

/**
 * The only place in `src/` allowed to enqueue anything — and only in wp-admin, only on the screens
 * this product owns, only one stylesheet and one script.
 *
 * ADR-177 refused a stylesheet when it was a *menu hack*; a skin that leaves the core markup
 * (`form-table`, `widefat`, `button`, `notice`) in place is a different thing. ADR-263 adds a single
 * script for save/delete feedback without a page reload (docs/ADMIN-TOAST-PLAN.md) — still zero
 * bytes on the front end, still only our screens, still no inline fragment. `tests/Arch/AdminAssetsTest`
 * enforces every one of those conditions: one `wp_enqueue_style`, one `wp_enqueue_script`, one
 * `wp_localize_script`, the `admin_enqueue_scripts` hook, a screen whitelist, no inline style.
 */
final class AdminSkin {

	/**
	 * Style and script handle, prefixed like everything else this plugin registers.
	 */
	public const HANDLE = 'lean-antispam-admin';

	/**
	 * Screen id of the top-level menu entry (`add_menu_page` with slug `antispam`).
	 *
	 * This one does not depend on the menu title, because the top-level hook is built from the slug.
	 */
	public const ROOT_SCREEN = 'toplevel_page_antispam';

	/**
	 * Page slugs of every screen this plugin owns, ours and the add-on's.
	 *
	 * Why the slugs and not the full screen ids: WordPress builds a submenu hook as
	 * `sanitize_title( menu title ) . '_page_' . page slug`, and the menu title here is the
	 * *translated* brand — matching `antispam_page_*` (or `lean-antispam_page_*`) would break on
	 * every locale that translates it, and it did: the first manual run caught the submenu screens
	 * loading no stylesheet at all. The slug, by contrast, is a constant of ours.
	 *
	 * `AdminAssetsTest` pins this list to the `PAGE` constants of the screens themselves, so a new
	 * screen cannot ship without the skin.
	 *
	 * @var list<string>
	 */
	public const SCREEN_SLUGS = array(
		'antispam',
		'antispam-status',
		'antispam-log',
		'antispam-history',
		'antispam-lists',
		'antispam-plan',
	);

	/**
	 * Translation keys the script reads through `window.lasAdmin.i18n`.
	 *
	 * Kept as literals so `tests/I18n` and grep see what reaches the browser, and so the payload
	 * stays a handful of strings instead of the whole catalogue.
	 *
	 * @var list<string>
	 */
	private const SCRIPT_KEYS = array(
		'toast.saved',
		'toast.deleted',
		'toast.added',
		'toast.imported',
		'toast.saved.plan',
		'toast.rolled',
		'toast.cleaned',
		'toast.scanned',
		'toast.error',
		'toast.saving',
		'toast.close',
		'modal.delete.title',
		'modal.delete.text',
		'modal.delete.ok',
		'modal.cancel',
	);

	/**
	 * Stylesheet path, relative to the plugin directory.
	 */
	private const STYLE = 'assets/admin.css';

	/**
	 * Script path, relative to the plugin directory.
	 */
	private const SCRIPT = 'assets/admin.js';

	/**
	 * Translator, for the strings the script needs.
	 *
	 * @param TranslatorInterface|null $translator Translations; defaults to the WordPress adapter.
	 */
	public function __construct( private readonly ?TranslatorInterface $translator = null ) {
	}

	/**
	 * Attaches the admin-only enqueue.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
	}

	/**
	 * Enqueues the skin — or nothing at all, on every other admin screen.
	 *
	 * @return void
	 */
	public function enqueue(): void {
		if ( ! self::ownsScreen( self::currentScreenId() ) ) {
			return;
		}

		$file = \defined( 'ANTISPAM_FILE' ) ? \constant( 'ANTISPAM_FILE' ) : '';

		if ( '' === $file ) {
			return;
		}

		$version = \defined( 'ANTISPAM_VERSION' ) ? \constant( 'ANTISPAM_VERSION' ) : '';
		$base    = \plugin_dir_url( $file );

		\wp_enqueue_style( self::HANDLE, $base . self::STYLE, array(), $version );
		\wp_enqueue_script( self::HANDLE, $base . self::SCRIPT, array(), $version, true );
		\wp_localize_script( self::HANDLE, 'lasAdmin', array( 'i18n' => $this->strings() ) );
	}

	/**
	 * The localized strings, keyed as the script looks them up.
	 *
	 * @return array<string,string>
	 */
	private function strings(): array {
		$translator = $this->translator ?? new WpTranslator();
		$strings    = array();

		foreach ( self::SCRIPT_KEYS as $key ) {
			$strings[ $key ] = $translator->t( $key );
		}

		return $strings;
	}

	/**
	 * Whether a screen id belongs to this plugin.
	 *
	 * The top-level screen is matched by its hook (`toplevel_page_antispam`); every submenu is
	 * matched by the page slug that follows WordPress's `_page_` marker, so the menu title may be
	 * translated freely. Every other plugin's and core's screen stays untouched.
	 *
	 * @param string $screenId Screen id from `get_current_screen()`.
	 * @return bool
	 */
	public static function ownsScreen( string $screenId ): bool {
		if ( self::ROOT_SCREEN === $screenId ) {
			return true;
		}

		$marker = \strpos( $screenId, '_page_' );

		if ( false === $marker ) {
			return false;
		}

		return \in_array( \substr( $screenId, $marker + 6 ), self::SCREEN_SLUGS, true );
	}

	/**
	 * Current admin screen id, or an empty string outside wp-admin.
	 *
	 * @return string
	 */
	private static function currentScreenId(): string {
		if ( ! \function_exists( 'get_current_screen' ) ) {
			return '';
		}

		$screen = \get_current_screen();

		return null === $screen ? '' : $screen->id;
	}
}
