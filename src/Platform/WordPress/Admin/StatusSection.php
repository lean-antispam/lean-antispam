<?php
/**
 * The status panel: what this site is running and what it decided lately (P7.6, ADR-102).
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
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;

/**
 * The first hour of a fresh install has one question: "is it doing anything?". Answering it used to
 * require the decision-log screen, a walk through settings, or `wp antispam status` — so the same
 * numbers are now on the settings screen, one glance away from the form.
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
	 * Window for the counters, in days — the same 30 the CLI reports.
	 */
	private const WINDOW = 30;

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
	 * The rows, as `translation key => value`. Values that are keys themselves are translated on output.
	 *
	 * Public because it is the whole logic of this screen: a test can pin the numbers without a browser,
	 * and the renderer stays dumb.
	 *
	 * @return array<string,string>
	 */
	public function rows(): array {
		$analytics = $this->log->analytics( self::WINDOW );
		$window    = $this->retention->days( $this->settings->get( SettingKey::RetentionDays )->asInt() );
		$recent    = $this->log->recent( $window, 1 );
		$last      = $recent[0] ?? null;

		$rows = array(
			'status.plugin_version' => $this->facts->pluginVersion(),
			'status.schema_version' => (string) $this->facts->schemaVersion(),
			'status.datasets'       => (string) \count( $this->facts->datasetFiles() ),
			'status.mode'           => $this->settings->get( SettingKey::DryRun )->asBool() ? 'status.observe' : 'status.enforce',
			'status.fail_mode'      => $this->settings->get( SettingKey::FailMode )->asString(),
			'status.retention'      => (string) $window,
			'status.decisions_30d'  => (string) \array_sum( $analytics['actions'] ),
			'status.fail_open_30d'  => (string) ( $analytics['reasons']['provider_degraded'] ?? 0 ),
			'status.last_decision'  => $this->lastDecision( $last ),
		);

		if ( null === $this->stats ) {
			return $rows;
		}

		$early = $this->stats->summary( self::WINDOW );

		$rows['status.early_blocked_30d'] = (string) ( $early['list'] + $early['flood'] + $early['tuning'] );
		$rows['status.early_would_block'] = (string) $early['would'];
		$rows['status.early_bots']        = \implode( ', ', \array_keys( $early['bots'] ) );
		$rows['status.early_bytes']       = ( $early['sampled'] ? '≈' : '' ) . (string) $early['bytes'];
		$rows['status.early_source']      = $early['sampled'] ? 'status.sampled' : 'status.exact';

		return $rows;
	}

	/**
	 * Renders the table.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			return;
		}

		echo '<h2>' . \esc_html( $this->translator->t( 'status.title' ) ) . '</h2>';
		echo '<p class="description">' . \esc_html( $this->translator->t( 'status.what' ) ) . '</p>';
		echo '<table class="widefat striped"><thead><tr>';
		echo '<th scope="col">' . \esc_html( $this->translator->t( 'status.col.field' ) ) . '</th>';
		echo '<th scope="col">' . \esc_html( $this->translator->t( 'status.col.value' ) ) . '</th>';
		echo '</tr></thead><tbody>';

		foreach ( $this->rows() as $key => $value ) {
			// A value that is itself a key is an enumeration (`enforce`/`observe`, `none`), translated
			// on output so the field list stays one flat map.
			$text = \str_starts_with( $value, 'status.' ) ? $this->translator->t( $value ) : $value;

			echo '<tr>';
			echo '<th scope="row">' . \esc_html( $this->translator->t( $key ) ) . '</th>';
			echo '<td>' . \esc_html( '' === $text ? $this->translator->t( 'status.none' ) : $text ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';
	}

	/**
	 * Newest decision as "when · action · reasons", or the `status.none` key when the log is empty.
	 *
	 * @param array<string,mixed>|null $row Newest log row.
	 * @return string
	 */
	private function lastDecision( ?array $row ): string {
		if ( null === $row ) {
			return 'status.none';
		}

		$parts = array();

		foreach ( array( 'created_at', 'action', 'reasons' ) as $column ) {
			$value = $row[ $column ] ?? '';

			if ( \is_scalar( $value ) && '' !== (string) $value ) {
				$parts[] = (string) $value;
			}
		}

		return array() === $parts ? 'status.none' : \implode( ' · ', $parts );
	}
}
