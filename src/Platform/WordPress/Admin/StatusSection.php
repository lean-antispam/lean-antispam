<?php
/**
 * The status panel: three blocks, one question each (docs/WP-UI-PLAN.md U2, ADR-249).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Platform\WordPress\Cli\DecisionLogReaderInterface;
use AntiSpam\Platform\WordPress\Cli\EarlyStatsInterface;
use AntiSpam\Platform\WordPress\Cli\SiteFactsInterface;
use AntiSpam\Platform\WordPress\Support\PlanBadge;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;

/**
 * The first hour of a fresh install has one question: "is it doing anything?". The first version of
 * this panel answered it with a fifteen-row table of database columns, two of which contradicted each
 * other (0 decisions next to 11 "would have blocked") and one of which printed a raw enum.
 *
 * It is now three blocks, in the order an admin asks:
 *
 * 1. **Now** — protection, plan, the last decision. Three tiles, no jargon.
 * 2. **In the last N days** — four numbers, and one line saying where each source ends (the early
 *    layer and the decision log are never mixed without that line). N is the *effective* retention
 *    window, not a hardcoded 30, so a paid site with 365 days is not told a twelfth of the truth.
 * 3. **Technical details** — a closed `<details>`: version, schema, datasets, the fail mode in words
 *    (never the raw enum), how counting works on this host, and what the retention ceiling is.
 *
 * It reads through the *same two read ports the CLI uses* (`DecisionLogReaderInterface`,
 * `SiteFactsInterface`) on purpose: a screen that computes its own version of "decisions in 30 days"
 * eventually disagrees with the command, and then nobody trusts either number.
 *
 * Nothing is enqueued and no JavaScript is added: `tests/Arch/NoFrontendAssetsTest` forbids assets on
 * the front end, and a plain table is what a shared host serves fastest anyway.
 */
final class StatusSection {

	/**
	 * Hook priority: above the settings form, since it is the first thing to read.
	 */
	public const PRIORITY = 5;

	/**
	 * Paid retention ceiling quoted in the retention line. Stated, not computed: the paid ceiling is
	 * declared by the add-on through `antispam_retention_days`, which this plugin may not read (ADR-084).
	 */
	public const PRO_DAYS = 365;

	/**
	 * Builds the panel.
	 *
	 * @param DecisionLogReaderInterface  $log Decision log reader (read-only by construction).
	 * @param SiteFactsInterface          $facts Version, schema and dataset facts.
	 * @param SettingsRepositoryInterface $settings Settings, for mode and retention.
	 * @param TranslatorInterface         $translator Translations.
	 * @param EarlyStatsInterface|null    $stats Early-layer counters, null on a host without them.
	 * @param RetentionPolicy             $retention Retention ceiling, for the window.
	 */
	public function __construct(
		private readonly DecisionLogReaderInterface $log,
		private readonly SiteFactsInterface $facts,
		private readonly SettingsRepositoryInterface $settings,
		private readonly TranslatorInterface $translator,
		private readonly ?EarlyStatsInterface $stats = null,
		private readonly RetentionPolicy $retention = new RetentionPolicy()
	) {
	}

	/**
	 * Attaches the render slot.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'antispam_settings_status_section', array( $this, 'render' ), self::PRIORITY, 0 );
	}

	/**
	 * Block 1: the three tiles. `translation key => value`, values that are keys are translated on output.
	 *
	 * @return array<string,string>
	 */
	public function now(): array {
		$last = $this->log->recent( 1, 1 )[0] ?? null;

		return array(
			'status.now.protect' => $this->protection( $last ),
			'status.plan'        => PlanBadge::text( PlanBadge::current(), $this->translator ),
			'status.now.last'    => $this->lastDecision( $last ),
		);
	}

	/**
	 * Block 2: the counters for the effective window, keyed by the label's translation key.
	 *
	 * The two sources are separate rows on purpose — the early layer counts requests refused *before*
	 * the page was built, the decision log counts what the engine did with a submission. Printing a
	 * total next to a partial count was the bug (docs/WP-UI-PLAN.md F-3).
	 *
	 * @return array<string,string>
	 */
	public function activity(): array {
		$window    = $this->window();
		$analytics = $this->log->analytics( $window );
		$rows      = array();

		if ( null !== $this->stats ) {
			$early = $this->stats->summary( $window );

			$rows['status.w30.early_bots'] = (string) ( $early['list'] + $early['flood'] + $early['tuning'] );
		}

		$rows['status.w30.blocked']  = (string) ( $analytics['actions']['block'] ?? 0 );
		$rows['status.w30.review']   = (string) ( $analytics['actions']['review'] ?? 0 );
		$rows['status.w30.fallback'] = (string) ( $analytics['reasons']['provider_degraded'] ?? 0 );

		return $rows;
	}

	/**
	 * Block 3: the technical rows, as `translation key => value`.
	 *
	 * Public because it is the whole logic of this screen: a test can pin the numbers without a browser,
	 * and the renderer stays dumb.
	 *
	 * @return array<string,string>
	 */
	public function rows(): array {
		return array(
			'status.plugin_version' => $this->facts->pluginVersion(),
			'status.schema_version' => (string) $this->facts->schemaVersion(),
			'status.datasets'       => (string) \count( $this->facts->datasetFiles() ),
			'status.mode'           => $this->settings->get( SettingKey::DryRun )->asBool() ? 'status.observe' : 'status.enforce',
			'status.fail_mode'      => $this->failMode( $this->settings->get( SettingKey::FailMode )->asString() ),
			'status.counting'       => $this->counting(),
			'status.retention_line' => $this->translator->t(
				'status.retention_line',
				array(
					'window'  => $this->window(),
					'ceiling' => $this->retention->ceiling(),
					'pro'     => self::PRO_DAYS,
				)
			),
		);
	}

	/**
	 * The window the counters use: the effective retention, at least one day.
	 *
	 * Not the constant 30 it used to be: a paid site keeping 365 days was shown a twelfth of its own
	 * numbers (docs/WP-UI-PLAN.md F-9), and a site that configured 14 days was counting days it no
	 * longer has.
	 *
	 * @return int
	 */
	public function window(): int {
		return $this->retention->days( $this->settings->get( SettingKey::RetentionDays )->asInt() );
	}

	/**
	 * Renders the three blocks.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			return;
		}

		$window = $this->window();

		echo '<section class="las-card">';
		echo '<h2 class="las-card__title">' . \esc_html( $this->translator->t( 'status.now.title' ) ) . ' ';
		PlanBadge::render( PlanBadge::current(), $this->translator );
		echo '</h2>';
		$this->tiles( $this->now() );
		echo '</section>';

		echo '<section class="las-card">';
		echo '<h2 class="las-card__title">' . \esc_html(
			$this->translator->t( 'status.w30.title', array( 'days' => $window ) )
		) . '</h2>';
		$this->tiles( $this->activity() );
		echo '<p class="description">' . \esc_html(
			$this->translator->t( 'status.w30.source', array( 'days' => $window ) )
		) . '</p>';
		echo '</section>';

		echo '<section class="las-card">';
		echo '<details><summary>' . \esc_html( $this->translator->t( 'status.details' ) ) . '</summary>';
		echo '<div class="las-table"><table class="widefat striped"><tbody>';

		foreach ( $this->rows() as $key => $value ) {
			echo '<tr>';
			echo '<th scope="row">' . \esc_html( $this->translator->t( $key ) ) . '</th>';
			echo '<td>' . \esc_html( $this->text( $value ) ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table></div></details></section>';
	}

	/**
	 * Prints one KPI grid, the very markup the first screen has always used.
	 *
	 * @param array<string,string> $tiles Translation key => value.
	 * @return void
	 */
	private function tiles( array $tiles ): void {
		echo '<div class="las-grid">';

		foreach ( $tiles as $key => $value ) {
			echo '<div class="las-stat">';
			echo '<span class="las-stat__value">' . \esc_html( $this->text( $value ) ) . '</span>';
			echo '<span class="las-stat__label">' . \esc_html( $this->translator->t( $key ) ) . '</span>';

			// The plan tile carries the way to the screen that changes it — when the build has one
			// (docs/WP-UI-PLAN.md U2 + U5). The free build prints no link at all.
			if ( 'status.plan' === $key && '' !== $this->planUrl() ) {
				echo '<a class="las-stat__link" href="' . \esc_url( $this->planUrl() ) . '">'
					. \esc_html( $this->translator->t( 'status.plan.link' ) ) . '</a>';
			}

			echo '</div>';
		}

		echo '</div>';
	}

	/**
	 * The Plan screen's URL, handed over by the add-on that owns that screen.
	 *
	 * A catalog build has no Plan screen, so the filter stays empty and no link is printed: a link to
	 * a page that is not registered is worse than a plain word (Guideline 5).
	 *
	 * @return string
	 */
	private function planUrl(): string {
		$url = \apply_filters( 'antispam_plan_url', '' );

		return \is_string( $url ) ? $url : '';
	}

	/**
	 * What the protection is doing right now, in one word: observing, waiting for its first submission,
	 * or working.
	 *
	 * @param array<string,mixed>|null $last Newest log row, null when the log is empty.
	 * @return string Translation key.
	 */
	private function protection( ?array $last ): string {
		if ( $this->settings->get( SettingKey::DryRun )->asBool() ) {
			return 'status.now.protect.observe';
		}

		return null === $last ? 'status.now.protect.waiting' : 'status.now.protect.on';
	}

	/**
	 * The fail mode as a key, never the raw enum value: `fail_open` on a screen that speaks Ukrainian
	 * was the i18n bug (docs/WP-UI-PLAN.md F-2).
	 *
	 * @param string $mode Stored `fail_mode`.
	 * @return string Translation key.
	 */
	private function failMode( string $mode ): string {
		return 'fail_closed' === $mode ? 'status.fail_mode.closed' : 'status.fail_mode.open';
	}

	/**
	 * One sentence about how the counters are counted on this host, instead of `sampled (no object cache)`.
	 *
	 * @return string Translation key.
	 */
	private function counting(): string {
		$early = $this->stats?->summary( $this->window() );

		if ( null === $early ) {
			return 'status.counting.exact';
		}

		return $early['sampled'] ? 'status.counting.sampled' : 'status.counting.exact';
	}

	/**
	 * One cell as printable text: a value that is itself a key is an enumeration (`enforce`/`observe`,
	 * a fail mode), translated on output so the field list stays one flat map. An empty value is a dash,
	 * never a sentence — "Nothing yet" in a table cell read like "nothing works" (F-6).
	 *
	 * @param string $value Raw row value.
	 * @return string
	 */
	private function text( string $value ): string {
		if ( '' === $value ) {
			return '—';
		}

		if ( \str_starts_with( $value, 'status.' ) || \str_starts_with( $value, 'settings.' ) ) {
			return $this->translator->t( $value );
		}

		return $value;
	}

	/**
	 * Newest decision in words: "Blocked · 2026-12-11 10:00", or `status.now.none`.
	 *
	 * The action is translated; the timestamp is printed as stored, because it is the same value the
	 * log screen and `wp antispam log` print.
	 *
	 * @param array<string,mixed>|null $row Newest log row.
	 * @return string
	 */
	private function lastDecision( ?array $row ): string {
		return $this->decisionLine( $row );
	}

	/**
	 * One decision as its parts: the action code, its translated label and the stored timestamp.
	 *
	 * Public so the Status screen can print the verdict as the log screen's pill and the timestamp
	 * beside it, without a second copy of the wording (docs/WP-UI-PLAN.md U5).
	 *
	 * @param array<string,mixed>|null $row Newest log row.
	 * @return array{action:string,label:string,when:string}
	 */
	public function decisionParts( ?array $row ): array {
		if ( null === $row ) {
			return array(
				'action' => '',
				'label'  => '',
				'when'   => '',
			);
		}

		$action = \is_scalar( $row['action'] ?? null ) ? (string) $row['action'] : '';
		$key    = 'status.action.' . $action;
		$label  = '' === $action ? '' : $this->translator->t( $key );
		$when   = \is_scalar( $row['created_at'] ?? null ) ? (string) $row['created_at'] : '';

		// An action this build does not know keeps its code instead of a raw translation key.
		if ( '' !== $label && $key === $label ) {
			$label = $action;
		}

		return array(
			'action' => $action,
			'label'  => $label,
			'when'   => $when,
		);
	}

	/**
	 * One decision as a sentence: "Blocked · 2026-12-11 10:00", or `status.now.none` for an empty log.
	 *
	 * Public since the Status screen lists the last twenty decisions with the very same wording
	 * (docs/WP-UI-PLAN.md U5): two renderings of one row would eventually disagree.
	 *
	 * @param array<string,mixed>|null $row Newest log row.
	 * @return string
	 */
	public function decisionLine( ?array $row ): string {
		$parts = $this->decisionParts( $row );
		$parts = \array_filter( array( $parts['label'], $parts['when'] ), static fn ( string $part ): bool => '' !== $part );

		return array() === $parts ? 'status.now.none' : \implode( ' · ', $parts );
	}
}
