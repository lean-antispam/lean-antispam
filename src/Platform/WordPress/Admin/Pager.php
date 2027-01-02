<?php
/**
 * Server-side paging for the admin tables.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;

/**
 * One pager for every table of ours: a page is a `paged` query argument and a pair of links.
 *
 * No JavaScript and no AJAX, for the same reason the screens have none (ADR-079): a link re-renders
 * the screen with another slice, and the back button keeps working. A table that fits on one page
 * prints nothing at all — a pager with a single page is noise.
 *
 * The markup is WordPress's own (`tablenav` / `tablenav-pages`), so the stock admin stylesheet styles
 * it without a single new rule here.
 */
final class Pager {

	/**
	 * Query argument carrying the page number.
	 */
	public const QUERY_ARG = 'paged';

	/**
	 * Rows per page for the screens that have no reason to differ.
	 */
	public const PER_PAGE = 100;

	/**
	 * The page the request asks for, never below one.
	 *
	 * @param WpRequestReader $request Query string, already sanitised.
	 * @return int
	 */
	public static function current( WpRequestReader $request ): int {
		$raw = $request->queryValue( self::QUERY_ARG );

		return \preg_match( '/^\d+$/', $raw ) === 1 ? \max( 1, (int) $raw ) : 1;
	}

	/**
	 * Rows to skip for a page.
	 *
	 * @param int $page   Page number, 1-based.
	 * @param int $perPage Rows per page.
	 * @return int
	 */
	public static function offset( int $page, int $perPage ): int {
		return \max( 0, $page - 1 ) * \max( 1, $perPage );
	}

	/**
	 * How many pages a total needs, at least one.
	 *
	 * @param int $total   Rows in the whole table.
	 * @param int $perPage Rows per page.
	 * @return int
	 */
	public static function pages( int $total, int $perPage ): int {
		return \max( 1, (int) \ceil( $total / \max( 1, $perPage ) ) );
	}

	/**
	 * Prints the pager, or nothing when everything fits on one page.
	 *
	 * @param string              $slug       Screen slug (`page=` argument).
	 * @param int                 $page       Current page, 1-based.
	 * @param int                 $total      Rows in the whole table.
	 * @param TranslatorInterface $translator Translations.
	 * @param int                 $perPage    Rows per page.
	 * @return void
	 */
	public static function render( string $slug, int $page, int $total, TranslatorInterface $translator, int $perPage = self::PER_PAGE ): void {
		$pages = self::pages( $total, $perPage );

		if ( $pages < 2 ) {
			return;
		}

		$page = \min( \max( 1, $page ), $pages );

		echo '<nav class="tablenav las-pager" aria-label="' . \esc_attr( $translator->t( 'pager.label' ) ) . '">';
		echo '<div class="tablenav-pages">';
		echo '<span class="displaying-num">' . \esc_html( $translator->t( 'pager.rows', array( 'total' => (string) $total ) ) ) . '</span> ';

		if ( $page > 1 ) {
			echo '<a class="button button-small" href="' . \esc_url( self::url( $slug, $page - 1 ) ) . '">'
				. \esc_html( $translator->t( 'pager.previous' ) ) . '</a> ';
		}

		echo '<span class="paging-input">' . \esc_html(
			$translator->t(
				'pager.page',
				array(
					'current' => (string) $page,
					'pages'   => (string) $pages,
				)
			)
		) . '</span>';

		if ( $page < $pages ) {
			echo ' <a class="button button-small" href="' . \esc_url( self::url( $slug, $page + 1 ) ) . '">'
				. \esc_html( $translator->t( 'pager.next' ) ) . '</a>';
		}

		echo '</div></nav>';
	}

	/**
	 * Address of one page of one screen.
	 *
	 * @param string $slug Screen slug.
	 * @param int    $page Page number.
	 * @return string
	 */
	private static function url( string $slug, int $page ): string {
		return \add_query_arg(
			array(
				'page'          => $slug,
				self::QUERY_ARG => $page,
			),
			\admin_url( 'admin.php' )
		);
	}
}
