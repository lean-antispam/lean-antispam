<?php
/**
 * Settings screen (Settings → Anti-Spam). Native form, no build step.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Contract\TranslatorInterface;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\TelemetryName;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTelemetry;
use AntiSpam\Platform\WordPress\Support\RetentionPolicy;

/**
 * Security contract (T8.1, T8.2, T8.5): capability check, nonce via settings_fields(),
 * sanitize_callback on every field, escape on every output.
 */
final class SettingsPage {

	/**
	 * Page slug.
	 */
	public const PAGE = 'antispam';

	/**
	 * Placeholder rendered instead of a stored secret; submitting it keeps the current value.
	 */
	public const SECRET_PLACEHOLDER = '********';

	/**
	 * Settings group name.
	 */
	public const GROUP = 'antispam';

	/**
	 * Hook an add-on renders the paid half of this screen on (ADR-084).
	 *
	 * Fired inside the settings form, after the core table: the licence field, the trial button and
	 * anything else a paid build sells belong to the add-on that sells them, not to a catalog archive
	 * that must not carry a locked feature (Guideline 5).
	 */
	public const PAID_SECTION_HOOK = 'antispam_settings_paid_section';

	/**
	 * Hook fired with the raw submitted settings, so an add-on can react to its own fields (ADR-084).
	 */
	public const SAVED_HOOK = 'antispam_settings_saved';

	/**
	 * Hook the status panel renders on, above the form (P7.6, ADR-102).
	 *
	 * Above the form on purpose: "is it doing anything?" is the first question of a fresh install, and
	 * it is answered by numbers this screen must not let the admin edit first.
	 */
	public const STATUS_SECTION_HOOK = 'antispam_settings_status_section';

	/**
	 * Builds the page.
	 *
	 * No licence provider: every entitlement-dependent row on this screen belongs to the add-on, which
	 * renders it through the paid hook (ADR-084, ADR-088).
	 *
	 * @param SettingsRepositoryInterface $settings Settings port.
	 * @param TranslatorInterface         $translator Translations.
	 */
	public function __construct(
		private readonly SettingsRepositoryInterface $settings,
		private readonly TranslatorInterface $translator
	) {
	}

	/**
	 * Attaches admin hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'admin_init', array( $this, 'registerSetting' ) );
		\add_action( 'admin_menu', array( $this, 'addPage' ), 9 );
	}

	/**
	 * Registers the option with a sanitize callback the Settings API always calls.
	 *
	 * The licence key is a separate option with its own callback, registered by the add-on that sells
	 * it, in this same group — so options.php has already checked the nonce and `manage_options`
	 * before either callback runs (ADR-062, ADR-084).
	 *
	 * @return void
	 */
	public function registerSetting(): void {
		\register_setting(
			self::GROUP,
			WpSettingsRepository::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => array(),
				'show_in_rest'      => false,
			)
		);
	}

	/**
	 * Adds the page under Settings.
	 *
	 * @return void
	 */
	public function addPage(): void {
		\add_menu_page(
			$this->translator->t( 'settings.title' ),
			$this->translator->t( 'settings.menu' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' ),
			'dashicons-shield-alt',
			81
		);

		// WordPress makes the first submenu item duplicate the parent (same label and slug). Adding it
		// explicitly keeps one clean list: Settings, lists, log, cleanup.
		\add_submenu_page(
			self::PAGE,
			$this->translator->t( 'settings.title' ),
			$this->translator->t( 'settings.menu' ),
			'manage_options',
			self::PAGE,
			array( $this, 'render' )
		);
	}

	/**
	 * Validates and normalises submitted settings. Ordering is enforced, not trusted.
	 *
	 * @param mixed $input Raw submitted values.
	 * @return array<string,string>
	 */
	public function sanitize( $input ): array {
		$raw    = \is_array( $input ) ? $input : array();
		$clean  = array();
		$fields = array(
			SettingKey::ThresholdBlock->value     => array( 1, 100 ),
			SettingKey::ThresholdReview->value    => array( 1, 100 ),
			SettingKey::ThresholdChallenge->value => array( 1, 100 ),
			SettingKey::RemoteTimeoutMs->value    => array( 100, 5000 ),
			SettingKey::ThresholdOrderHold->value => array( 1, 100 ),
			SettingKey::ReputationTtl->value      => array( 60, 604800 ),
		);

		foreach ( $fields as $key => $range ) {
			$value = $raw[ $key ] ?? null;

			if ( ! \is_scalar( $value ) ) {
				continue;
			}

			$clean[ $key ] = (string) \max( $range[0], \min( $range[1], (int) $value ) );
		}

		$secret = $raw[ SettingKey::ReputationApiKey->value ] ?? null;

		if ( \is_string( $secret ) && self::SECRET_PLACEHOLDER !== $secret ) {
			$clean[ SettingKey::ReputationApiKey->value ] = 1 === \preg_match( '/^[A-Za-z0-9]{16,128}$/', $secret ) ? $secret : '';
		}

		// Retention is bounded by the licence, not by the form: the number a paid site posts is kept,
		// everything above the ceiling is clamped here as well as at purge time (ADR-075).
		$retention = $raw[ SettingKey::RetentionDays->value ] ?? null;

		if ( \is_scalar( $retention ) ) {
			$ceiling = ( new RetentionPolicy() )->ceiling();

			$clean[ SettingKey::RetentionDays->value ] = (string) \max( 1, \min( $ceiling, (int) $retention ) );
		}

		$mode = $raw[ SettingKey::FailMode->value ] ?? null;

		$clean[ SettingKey::FailMode->value ] = \is_string( $mode ) && null !== FailMode::tryFrom( $mode )
			? $mode
			: FailMode::FailOpen->value;

		// Opt-in (ADR-040): an unchecked box is absent from the request, so "on" must be explicit —
		// and opting out deletes what was recorded instead of leaving it behind.
		$telemetry = $raw[ SettingKey::TelemetryEnabled->value ] ?? null;
		$enabled   = \is_scalar( $telemetry ) && \in_array( (string) $telemetry, array( '1', 'on', 'true' ), true );

		$clean[ SettingKey::TelemetryEnabled->value ] = $enabled ? '1' : '0';

		// Login throttling is on out of the box (SettingKey::LoginGuard); the checkbox is the only
		// control for it, and an unchecked box arrives as an absent field — that is "off".
		$guard = $raw[ SettingKey::LoginGuard->value ] ?? null;

		$clean[ SettingKey::LoginGuard->value ] = \is_scalar( $guard ) && \in_array( (string) $guard, array( '1', 'on', 'true' ), true ) ? '1' : '0';

		// Dry run (ADR-098): an absent checkbox is "off" — the safe direction for a mode that stops
		// the plugin from protecting.
		$dryRun = $raw[ SettingKey::DryRun->value ] ?? null;

		$clean[ SettingKey::DryRun->value ] = \is_scalar( $dryRun ) && \in_array( (string) $dryRun, array( '1', 'on', 'true' ), true ) ? '1' : '0';

		// The early layer's list deny is on by default, so an absent box means the operator turned it off.
		$earlyList = $raw[ SettingKey::EarlyListDeny->value ] ?? null;

		$clean[ SettingKey::EarlyListDeny->value ] = \is_scalar( $earlyList ) && \in_array( (string) $earlyList, array( '1', 'on', 'true' ), true ) ? '1' : '0';

		// A ticked box is "deny", an absent one is "log": the same convention as the other checkboxes, with
		// the safe direction as the default.
		$floodMode = $raw[ SettingKey::EarlyFloodMode->value ] ?? null;

		$clean[ SettingKey::EarlyFloodMode->value ] = \is_scalar( $floodMode ) && \in_array( (string) $floodMode, array( '1', 'on', 'true' ), true ) ? 'deny' : 'log';

		$floodLimit  = $raw[ SettingKey::EarlyFloodLimit->value ] ?? null;
		$floodWindow = $raw[ SettingKey::EarlyFloodWindow->value ] ?? null;

		$clean[ SettingKey::EarlyFloodLimit->value ]  = (string) \max( 1, \min( 1000, (int) ( \is_scalar( $floodLimit ) ? $floodLimit : 20 ) ) );
		$clean[ SettingKey::EarlyFloodWindow->value ] = (string) \max( 1, \min( 3600, (int) ( \is_scalar( $floodWindow ) ? $floodWindow : 60 ) ) );

		// The update channel is opt-in and off unless ticked (ADR-071): an absent box means "off".
		$updates = $raw[ SettingKey::DatasetUpdates->value ] ?? null;

		$clean[ SettingKey::DatasetUpdates->value ] = \is_scalar( $updates ) && \in_array( (string) $updates, array( '1', 'on', 'true' ), true ) ? '1' : '0';

		if ( ! $enabled && $this->settings->get( SettingKey::TelemetryEnabled )->asBool() ) {
			WpTelemetry::clear();
		}

		// An add-on may own fields in this form — the licence key, the trial button — so it gets the raw
		// submission and decides what to do with them; this callback owns the core settings (ADR-084).
		// Literal on purpose: the hook name is a string contract with the add-on, and a constant here
		// would hide it from `grep` (a test pins both to the same value).
		\do_action( 'antispam_settings_saved', $raw );

		$thresholds = array(
			(int) ( $clean[ SettingKey::ThresholdBlock->value ] ?? 70 ),
			(int) ( $clean[ SettingKey::ThresholdReview->value ] ?? 50 ),
			(int) ( $clean[ SettingKey::ThresholdChallenge->value ] ?? 35 ),
		);

		\rsort( $thresholds );

		$clean[ SettingKey::ThresholdBlock->value ]     = (string) $thresholds[0];
		$clean[ SettingKey::ThresholdReview->value ]    = (string) $thresholds[1];
		$clean[ SettingKey::ThresholdChallenge->value ] = (string) $thresholds[2];

		return $clean;
	}

	/**
	 * Renders the settings form.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! \current_user_can( 'manage_options' ) ) {
			\wp_die( \esc_html( $this->translator->t( 'settings.forbidden' ) ) );
		}

		$mode = $this->settings->get( SettingKey::FailMode )->asString();
		$key  = $this->settings->get( SettingKey::ReputationApiKey )->asString();

		echo '<div class="wrap">';
		echo '<h1>' . \esc_html( $this->translator->t( 'settings.title' ) ) . '</h1>';

		// A top-level menu page never loads `wp-admin/options-head.php`, which is where WordPress
		// prints the "Settings saved." notice for options screens — so a save looked silent until the
		// screen asked for the errors itself.
		if ( \function_exists( 'settings_errors' ) ) {
			\settings_errors();
		}

		echo '<p>' . \esc_html( $this->translator->t( 'settings.intro' ) ) . '</p>';

		// Version, schema, datasets, mode and the last decision — the answer to "is it doing anything?",
		// rendered before the form that changes it. Literal hook name, like the paid section below: a
		// constant would hide the contract between the free page and its sections from `grep`.
		\do_action( 'antispam_settings_status_section' );

		echo '<form method="post" action="options.php">';

		\settings_fields( self::GROUP );

		echo '<table class="form-table" role="presentation"><tbody>';

		$this->selectRow(
			SettingKey::FailMode->value,
			'settings.fail_mode',
			$mode,
			array(
				FailMode::FailOpen->value   => 'settings.fail_mode.open',
				FailMode::FailClosed->value => 'settings.fail_mode.closed',
			)
		);

		$this->numberRow( SettingKey::ThresholdChallenge->value, 'settings.threshold.challenge', $this->settings->get( SettingKey::ThresholdChallenge )->asInt(), 1, 100 );
		$this->numberRow( SettingKey::ThresholdReview->value, 'settings.threshold.review', $this->settings->get( SettingKey::ThresholdReview )->asInt(), 1, 100 );
		$this->numberRow( SettingKey::ThresholdBlock->value, 'settings.threshold.block', $this->settings->get( SettingKey::ThresholdBlock )->asInt(), 1, 100 );
		$this->numberRow( SettingKey::RemoteTimeoutMs->value, 'settings.remote_timeout', $this->settings->get( SettingKey::RemoteTimeoutMs )->asInt(), 100, 5000 );
		// The WooCommerce hold threshold is rendered by the add-on that sells order scoring (ADR-088).
		$this->numberRow( SettingKey::ReputationTtl->value, 'settings.reputation_ttl', $this->settings->get( SettingKey::ReputationTtl )->asInt(), 60, 604800 );
		$this->textRow( SettingKey::ReputationApiKey->value, 'settings.reputation_key', '' === $key ? '' : self::SECRET_PLACEHOLDER );
		$this->checkRow( SettingKey::LoginGuard->value, 'settings.login_guard', $this->settings->get( SettingKey::LoginGuard )->asBool() );
		// Observe-only mode (ADR-098): off by default, because a fresh install must protect.
		$this->checkRow( SettingKey::DryRun->value, 'settings.dry_run', $this->settings->get( SettingKey::DryRun )->asBool() );
		echo '<tr><td colspan="2"><p class="description">' . \esc_html( $this->translator->t( 'settings.dry_run.what' ) ) . '</p></td></tr>';
		// The early layer's list deny is on by default (ADR-105, decision B), so the switch that turns it
		// off has to exist: a false positive must be fixable from the screen, not from the database.
		$this->checkRow(
			SettingKey::EarlyListDeny->value,
			'settings.early_list_deny',
			$this->settings->get( SettingKey::EarlyListDeny )->asBool()
		);
		echo '<tr><td colspan="2"><p class="description">' . \esc_html( $this->translator->t( 'settings.early_list_deny.what' ) ) . '</p></td></tr>';
		// Flood counting observes by default (ADR-105/107): false positives here are shared addresses, so
		// the same crew that pays for the traffic decides when the deny is switched on.
		$this->checkRow(
			SettingKey::EarlyFloodMode->value,
			'settings.early_flood_deny',
			'deny' === $this->settings->get( SettingKey::EarlyFloodMode )->asString()
		);
		echo '<tr><td colspan="2"><p class="description">' . \esc_html( $this->translator->t( 'settings.early_flood_deny.what' ) ) . '</p></td></tr>';
		$this->numberRow( SettingKey::EarlyFloodLimit->value, 'settings.early_flood_limit', $this->settings->get( SettingKey::EarlyFloodLimit )->asInt(), 1, 1000 );
		$this->numberRow( SettingKey::EarlyFloodWindow->value, 'settings.early_flood_window', $this->settings->get( SettingKey::EarlyFloodWindow )->asInt(), 1, 3600 );
		$this->numberRow(
			SettingKey::RetentionDays->value,
			'settings.retention_days',
			$this->settings->get( SettingKey::RetentionDays )->asInt(),
			1,
			( new RetentionPolicy() )->ceiling()
		);

		// Available on every plan (ADR-072): the plan decides how often the job runs, not whether the
		// lists may be refreshed at all — so this checkbox stays on the free screen even though the
		// field it used to sit next to (the licence key) now belongs to the add-on (ADR-084).
		$this->checkRow( SettingKey::DatasetUpdates->value, 'settings.dataset_updates', $this->settings->get( SettingKey::DatasetUpdates )->asBool() );
		echo '<tr><td colspan="2"><p class="description">' . \esc_html( $this->translator->t( 'settings.dataset_updates.what' ) ) . '</p></td></tr>';

		echo '</tbody></table>';

		$this->telemetrySection();

		// The paid half of this screen belongs to the add-on that sells it: a catalog build fires this
		// hook with nothing listening, so it ships no field that could unlock something (ADR-084).
		\do_action( 'antispam_settings_paid_section' );

		\submit_button( $this->translator->t( 'settings.save' ) );

		echo '</form></div>';
	}

	/**
	 * Opt-in block: the checkbox, what it counts, and what has been counted so far.
	 *
	 * Stays inside the settings form on purpose — a separate screen would be a second place to
	 * check capability and nonce for a single checkbox (ADR-059).
	 *
	 * @return void
	 */
	private function telemetrySection(): void {
		$enabled  = $this->settings->get( SettingKey::TelemetryEnabled )->asBool();
		$counters = $this->telemetry()->counters();

		echo '<h2>' . \esc_html( $this->translator->t( 'settings.telemetry.heading' ) ) . '</h2>';
		echo '<p class="description">' . \esc_html( $this->translator->t( 'settings.telemetry.what' ) ) . '</p>';
		echo '<ul class="description">';

		// One sentence per counted event, taken from the enum itself: a new case cannot be added
		// without its disclosure, because `TelemetryTest` demands the matching translation key.
		foreach ( TelemetryName::cases() as $case ) {
			// Built, not literal: a literal fragment would look like a key of its own to
			// `FormIntegrationsTest::test_every_translator_key_is_extractable`.
			$disclosure = 'settings.telemetry.' . $case->value;

			echo '<li>' . \esc_html( $this->translator->t( $disclosure ) ) . '</li>';
		}

		echo '</ul>';
		echo '<table class="form-table" role="presentation"><tbody>';
		$this->checkRow( SettingKey::TelemetryEnabled->value, 'settings.telemetry.enabled', $enabled );
		echo '</tbody></table>';

		if ( ! $enabled ) {
			return;
		}

		echo '<h3>' . \esc_html( $this->translator->t( 'settings.telemetry.counts' ) ) . '</h3>';

		if ( array() === $counters ) {
			echo '<p class="description">' . \esc_html( $this->translator->t( 'settings.telemetry.empty' ) ) . '</p>';

			return;
		}

		echo '<ul class="description">';

		foreach ( $counters as $name => $count ) {
			echo '<li>' . \esc_html( $name . ': ' . $count ) . '</li>';
		}

		echo '</ul>';
	}

	/**
	 * Telemetry recorder built on the same settings port the page already holds.
	 *
	 * @return WpTelemetry
	 */
	private function telemetry(): WpTelemetry {
		return new WpTelemetry( $this->settings );
	}

	/**
	 * Renders one select row.
	 *
	 * @param string               $name Field name.
	 * @param string               $labelKey Translation key for the label.
	 * @param string               $current Current value.
	 * @param array<string,string> $options Value => translation key.
	 * @return void
	 */
	private function selectRow( string $name, string $labelKey, string $current, array $options ): void {
		echo '<tr><th scope="row"><label for="' . \esc_attr( $name ) . '">' . \esc_html( $this->translator->t( $labelKey ) ) . '</label></th><td>';
		echo '<select id="' . \esc_attr( $name ) . '" name="' . \esc_attr( WpSettingsRepository::OPTION . '[' . $name . ']' ) . '">';

		foreach ( $options as $value => $translationKey ) {
			echo '<option value="' . \esc_attr( $value ) . '"' . \selected( $current, $value, false ) . '>' . \esc_html( $this->translator->t( $translationKey ) ) . '</option>';
		}

		echo '</select></td></tr>';
	}

	/**
	 * Renders one checkbox row. An unchecked box is simply absent from the request.
	 *
	 * @param string $name Field name.
	 * @param string $labelKey Translation key for the label.
	 * @param bool   $checked Whether it is on.
	 * @return void
	 */
	private function checkRow( string $name, string $labelKey, bool $checked ): void {
		echo '<tr><th scope="row"><label for="' . \esc_attr( $name ) . '">' . \esc_html( $this->translator->t( $labelKey ) ) . '</label></th><td>';
		echo '<input type="checkbox" id="' . \esc_attr( $name ) . '" name="' . \esc_attr( WpSettingsRepository::OPTION . '[' . $name . ']' ) . '" value="1"' . \checked( $checked, true, false ) . ' />';
		echo '</td></tr>';
	}

	/**
	 * Renders one text row (used for secrets, which are never echoed back).
	 *
	 * @param string $name Field name.
	 * @param string $labelKey Translation key for the label.
	 * @param string $current Value to show — a placeholder for stored secrets.
	 * @return void
	 */
	private function textRow( string $name, string $labelKey, string $current ): void {
		echo '<tr><th scope="row"><label for="' . \esc_attr( $name ) . '">' . \esc_html( $this->translator->t( $labelKey ) ) . '</label></th><td>';
		echo '<input type="password" class="regular-text" autocomplete="off" id="' . \esc_attr( $name ) . '" name="' . \esc_attr( WpSettingsRepository::OPTION . '[' . $name . ']' ) . '"';
		echo ' value="' . \esc_attr( $current ) . '" />';
		echo '</td></tr>';
	}

	/**
	 * Renders one number row.
	 *
	 * @param string $name Field name.
	 * @param string $labelKey Translation key for the label.
	 * @param int    $current Current value.
	 * @param int    $min Minimum.
	 * @param int    $max Maximum.
	 * @return void
	 */
	private function numberRow( string $name, string $labelKey, int $current, int $min, int $max ): void {
		echo '<tr><th scope="row"><label for="' . \esc_attr( $name ) . '">' . \esc_html( $this->translator->t( $labelKey ) ) . '</label></th><td>';
		echo '<input type="number" class="small-text" id="' . \esc_attr( $name ) . '" name="' . \esc_attr( WpSettingsRepository::OPTION . '[' . $name . ']' ) . '"';
		echo ' value="' . \esc_attr( (string) $current ) . '" min="' . \esc_attr( (string) $min ) . '" max="' . \esc_attr( (string) $max ) . '" step="1" />';
		echo '</td></tr>';
	}
}
