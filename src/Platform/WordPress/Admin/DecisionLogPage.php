<?php
/**
 * The decision-log screen: what the plugin decided and why (ADR-076).
 *
 * `readme.txt` has promised this screen since 1.0 ("Check the decision log first"), and the rows have
 * been written since S4. Seeing your own log is part of the base product, so the table lives here; the
 * shapes an add-on sells — the aggregate view and the one-click allow-list entry — arrive through the
 * three hooks below (ADR-087).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Support\CodeLabel;
use AntiSpam\Platform\WordPress\Support\Pill;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;

/**
 * A plain table: no build step, no JavaScript, and every value escaped on output.
 *
 * Hooks this screen publishes for an add-on:
 * - `antispam_decision_log_section( int $days )` — above the table (the aggregate view).
 * - `antispam_decision_log_row_actions( array $actions, array $row )` — per row; the column appears
 *   only when some row answers with something.
 * - `antispam_decision_log_footer( int $days )` — below the table (explanatory copy).
 */
final class DecisionLogPage {

	/**
	 * Page slug.
	 */
	public const PAGE = 'antispam-log';

	/**
	 * Rows per screen; the window itself comes from the retention policy.
	 */
	public const PER_PAGE = 100;

	/**
	 * Hook an add-on renders above the table on.
	 */
	public const SECTION_HOOK = 'antispam_decision_log_section';

	/**
	 * Hook an add-on renders below the table on.
	 */
	public const FOOTER_HOOK = 'antispam_decision_log_footer';

	/**
	 * Filter an add-on answers with action markup for one row.
	 */
	public const ROW_ACTIONS_HOOK = 'antispam_decision_log_row_actions';

	/**
	 * Builds the page.
	 *
	 * @param WpDecisionLog               $log Decision log.
	 * @param TranslatorInterface         $translator Translations.
	 * @param RetentionPolicy             $retention Retention ceiling.
	 * @param SettingsRepositoryInterface $settings Settings port, read for the window.
	 * @param WpRequestReader|null        $request Query reader; the WordPress one by default.
	 */
	public function __construct(
		private readonly WpDecisionLog $log,
		private readonly TranslatorInterface $translator,
		private readonly RetentionPolicy $retention = new RetentionPolicy(),
		private readonly SettingsRepositoryInterface $settings = new WpSettingsRepository(),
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
			$this->translator->t( 'log.title' ),
			$this->translator->t( 'log.menu' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Renders the table.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html( $this->translator->t( 'settings.forbidden' ) ), '', array( 'response' => 403 ) );
		}

		$days  = $this->retention->days( $this->settings->get( SettingKey::RetentionDays )->asInt() );
		$total = $this->log->countRecent( $days );
		$page  = \min( Pager::current( $this->request() ), Pager::pages( $total, self::PER_PAGE ) );
		$rows  = $this->log->recent( $days, self::PER_PAGE, Pager::offset( $page, self::PER_PAGE ) );

		echo '<div class="wrap las-wrap">';
		echo '<div class="las-hero"><div>';
		echo '<h1 class="las-hero__title">' . \esc_html( $this->translator->t( 'log.title' ) ) . '</h1>';
		echo '<p class="las-hero__sub">' . \esc_html( $this->translator->t( 'log.what' ) ) . '</p>';
		echo '</div></div>';

		// Literals at the call sites on purpose: a hook name is a string contract with the add-on, and a
		// constant here would hide it from `grep` (a test pins both to the same value).
		\do_action( 'antispam_decision_log_section', $days );

		if ( array() === $rows ) {
			echo '<p class="las-empty">' . \esc_html( $this->translator->t( 'log.empty' ) ) . '</p></div>';

			return;
		}

		// Asked before the header on purpose: a per-row filter cannot add a column halfway down a table,
		// so the column count has to be decided once, from every row at the same time.
		$actions = array();

		foreach ( $rows as $index => $row ) {
			$actions[ $index ] = self::fragments( \apply_filters( 'antispam_decision_log_row_actions', array(), $row ) );
		}

		$hasActions = array() !== \array_filter( $actions );

		echo '<div class="las-table"><table class="widefat striped"><thead><tr>';

		foreach ( array( 'log.col.when', 'log.col.kind', 'log.col.action', 'log.col.score', 'log.col.reasons' ) as $column ) {
			echo '<th scope="col">' . \esc_html( $this->translator->t( $column ) ) . '</th>';
		}

		if ( $hasActions ) {
			echo '<th scope="col">' . \esc_html( $this->translator->t( 'log.col.allow' ) ) . '</th>';
		}

		echo '</tr></thead><tbody>';

		foreach ( $rows as $index => $row ) {
			echo '<tr>';

			foreach ( array( 'created_at', 'kind', 'action', 'score', 'reasons' ) as $column ) {
				$text = $this->value( $row, $column );

				// The column stores codes; a site owner reads words (CodeLabel).
				if ( 'kind' === $column ) {
					$text = CodeLabel::kind( $text, $this->translator );
				}

				if ( 'reasons' === $column ) {
					$text = CodeLabel::reasons( $text, $this->translator );
				}

				// Dry run (ADR-098): the row says what was done *and* what the thresholds wanted, so
				// nobody has to guess what switching the mode off would do.
				if ( 'action' === $column ) {
					$text = CodeLabel::action( $text, $this->translator );

					if ( '' !== $this->value( $row, 'would_action' ) ) {
						$text .= ' — ' . $this->translator->t(
							'log.dry',
							array( 'action' => CodeLabel::action( $this->value( $row, 'would_action' ), $this->translator ) )
						);
					}
				}

				// The verdict is the one cell a scan of the table is looking for, so it carries the
				// pill (ADR-243). `Pill::html()` escapes both halves, and
				// `wp_kses_post()` lets a static analyser see that on the output line too.
				if ( 'action' === $column ) {
					echo \wp_kses_post( '<td>' . Pill::html( $this->value( $row, 'action' ), $text ) . '</td>' );

					continue;
				}

				echo '<td>' . \esc_html( $text ) . '</td>';
			}

			if ( $hasActions ) {
				// The fragment is markup an add-on built, so it is filtered to what a post may contain
				// even though every add-on escapes its own output (ADR-087).
				echo '<td>' . \wp_kses_post( \implode( '', $actions[ $index ] ) ) . '</td>';
			}

			echo '</tr>';
		}

		echo '</tbody></table></div>';

		Pager::render( self::PAGE, $page, $total, $this->translator, self::PER_PAGE );

		\do_action( 'antispam_decision_log_footer', $days );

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
	 * Action fragments from a filter answer, keeping strings only.
	 *
	 * @param mixed $fragments Value an add-on answered with.
	 * @return list<string>
	 */
	private static function fragments( mixed $fragments ): array {
		if ( ! \is_array( $fragments ) ) {
			return array();
		}

		$out = array();

		foreach ( $fragments as $fragment ) {
			if ( \is_string( $fragment ) && '' !== \trim( $fragment ) ) {
				$out[] = $fragment;
			}
		}

		return $out;
	}

	/**
	 * One cell value, as a printable string.
	 *
	 * @param array<string,mixed> $row Log row.
	 * @param string              $column Column name.
	 * @return string
	 */
	private function value( array $row, string $column ): string {
		$value = $row[ $column ] ?? '';

		return \is_scalar( $value ) ? (string) $value : '';
	}
}
