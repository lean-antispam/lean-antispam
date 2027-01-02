<?php
/**
 * ADR-084 — the licence block moved to the add-on: key, plan state, trial, and the hook contract.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\LicenseProviderInterface;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Support\Edition;
use AntiSpam\Platform\WordPress\Support\LicenseOptions;
use AntiSpam\Pro\LicenseSection;
use AntiSpam\Pro\TrialPolicy;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The same security contract the field had inside the free plugin still holds — the option is
 * registered in the free plugin's settings group, and the value is only ever a well-formed key.
 */
final class LicenseSectionTest extends WordPressTestCase {

	/**
	 * Cron stubs for the sanitizer, which rescales the dataset job when the plan changes (ADR-063).
	 *
	 * @return void
	 */
	private function stubCron(): void {
		Functions\when( 'wp_next_scheduled' )->justReturn( false );
		Functions\when( 'wp_schedule_event' )->justReturn( true );
		Functions\when( 'wp_clear_scheduled_hook' )->justReturn( true );
	}

	/**
	 * The block under test.
	 *
	 * @return LicenseSection
	 */
	private function section(): LicenseSection {
		return new LicenseSection( new WpTranslator() );
	}

	/**
	 * Renders the block, with the submit button stub it needs (docs/WP-UI-PLAN.md U1).
	 *
	 * @return string
	 */
	private function renderHtml(): string {
		Functions\when( 'submit_button' )->alias(
			static function ( $text = null, $type = 'primary', $name = 'submit', $wrap = true ): void {
				unset( $type, $wrap );

				$button = '<input type="submit" name="' . \htmlspecialchars( (string) $name, \ENT_QUOTES ) . '" value="'
					. \htmlspecialchars( (string) $text, \ENT_QUOTES ) . '" />';

				// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test double, nothing is printed to a browser.
				echo $button;
			}
		);

		\ob_start();
		$this->section()->render();
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}

	/**
	 * A well-formed key is stored as pasted, surrounding whitespace dropped.
	 *
	 * @return void
	 */
	public function test_a_well_formed_key_is_stored(): void {
		$key = 'LA1.' . \str_repeat( 'a', 24 ) . '.' . \str_repeat( 'b', 64 );

		$this->stubCron();
		self::assertSame( $key, $this->section()->sanitize( '  ' . $key . ' ' ) );
	}

	/**
	 * The masked placeholder means "unchanged", so re-saving the form never wipes the key.
	 *
	 * @return void
	 */
	public function test_the_placeholder_keeps_the_stored_key(): void {
		$key = 'LA1.' . \str_repeat( 'c', 24 ) . '.' . \str_repeat( 'd', 64 );
		$this->options()->set( LicenseOptions::KEY, $key );

		$this->stubCron();
		self::assertSame( $key, $this->section()->sanitize( SettingsPage::SECRET_PLACEHOLDER ) );
	}

	/**
	 * Clearing the field is how a key is removed.
	 *
	 * @return void
	 */
	public function test_an_empty_field_removes_the_key(): void {
		$this->options()->set( LicenseOptions::KEY, 'LA1.' . \str_repeat( 'e', 24 ) . '.' . \str_repeat( 'f', 64 ) );

		$this->stubCron();
		self::assertSame( '', $this->section()->sanitize( '' ) );
	}

	/**
	 * A truncated paste must not replace a working key, and must leave a message behind.
	 *
	 * @return void
	 */
	public function test_a_malformed_key_is_rejected_and_the_previous_key_kept(): void {
		$key = 'LA1.' . \str_repeat( 'g', 24 ) . '.' . \str_repeat( 'h', 64 );
		$this->options()->set( LicenseOptions::KEY, $key );

		$this->stubCron();
		self::assertSame( $key, $this->section()->sanitize( 'LA1.not-a-key' ) );
		self::assertSame( 'invalid', $this->transients()->get( LicenseSection::ERROR_TRANSIENT ) );
	}

	/**
	 * An absent licence field must not delete a working key.
	 *
	 * WordPress sanitizes every registered option, even when its field is missing from the request.
	 *
	 * @return void
	 */
	public function test_an_absent_field_keeps_the_stored_key(): void {
		$key = 'LA1.' . \str_repeat( 'i', 24 ) . '.' . \str_repeat( 'j', 64 );
		$this->options()->set( LicenseOptions::KEY, $key );

		self::assertSame( $key, $this->section()->sanitize( null ) );
	}

	/**
	 * The trial checkbox lives in the free plugin's form, so it reuses the nonce and capability check
	 * — and it writes the start timestamp exactly once (ADR-064).
	 *
	 * @return void
	 */
	public function test_the_trial_can_be_started_once(): void {
		$this->stubCron();

		$this->section()->onSaved( array( LicenseSection::TRIAL_FIELD => '1' ) );

		$started = (int) $this->options()->get( TrialPolicy::OPTION );

		self::assertGreaterThan( 0, $started );

		// A second save with the box ticked again must not move the timestamp.
		$this->section()->onSaved( array( LicenseSection::TRIAL_FIELD => '1' ) );

		self::assertSame( $started, (int) $this->options()->get( TrialPolicy::OPTION ) );
	}

	/**
	 * A save without the box changes nothing, and an add-on's other fields are ignored here.
	 *
	 * @return void
	 */
	public function test_a_save_without_the_trial_box_starts_nothing(): void {
		$this->section()->onSaved( array( 'fail_mode' => 'open' ) );

		self::assertSame( '', $this->options()->get( TrialPolicy::OPTION, '' ) );
	}

	/**
	 * The block renders the key field and says Free honestly when nothing is stored.
	 *
	 * @return void
	 */
	public function test_the_block_renders_the_key_field(): void {
		$html = $this->renderHtml();

		self::assertStringContainsString( 'name="' . LicenseOptions::KEY . '"', $html );
		self::assertStringContainsString( 'No licence installed', $html );
		self::assertStringNotContainsString( 'dataset_updates', $html, 'the free screen owns that checkbox (ADR-072)' );
	}

	/**
	 * Docs/WP-UI-PLAN.md U1: the verdict sits at the top of the card and the key has its own button.
	 *
	 * @return void
	 */
	public function test_the_card_shows_the_verdict_and_its_own_save_button(): void {
		EntitlementRegistry::declareProvider(
			new class() implements LicenseProviderInterface {
				/**
				 * A key this build cannot verify.
				 *
				 * @return Entitlement
				 */
				public function entitlement(): Entitlement {
					return Entitlement::of( Plan::Free, LicenseStatus::Invalid );
				}
			}
		);

		$html = $this->renderHtml();

		self::assertStringContainsString( 'name="antispam-license-save"', $html );
		self::assertStringContainsString( 'Save key', $html );
		self::assertStringContainsString( 'notice-warning', $html );
		self::assertStringContainsString( 'not signed by this package', $html );
		self::assertLessThan(
			\strpos( $html, 'name="' . LicenseOptions::KEY . '"' ),
			\strpos( $html, 'not signed by this package' ),
			'the verdict is read before the field it is about'
		);
	}

	/**
	 * A site without a key gets no verdict banner: "no key" is not a verdict.
	 *
	 * @return void
	 */
	public function test_a_missing_key_prints_no_verdict(): void {
		$html = $this->renderHtml();

		self::assertStringNotContainsString( 'notice-success', $html );
		self::assertStringNotContainsString( 'notice-warning', $html );
	}

	/**
	 * A build that sells nothing renders nothing: an add-on without rows has no field to show.
	 *
	 * @return void
	 */
	public function test_the_block_is_silent_without_paid_rows(): void {
		EntitlementRegistry::reset();

		try {
			self::assertFalse( Edition::hasPaidFeatures() );

			self::assertSame( '', $this->renderHtml() );
		} finally {
			EntitlementRegistry::declareRows( \AntiSpam\Pro\PlanTable::rows() );
		}
	}

	/**
	 * The add-on registers on the free plugin's published hook names, so the two cannot drift.
	 *
	 * @return void
	 */
	public function test_the_hook_names_are_the_published_contract(): void {
		self::assertSame( 'antispam_settings_paid_section', SettingsPage::PAID_SECTION_HOOK );
		self::assertSame( 'antispam_settings_saved', SettingsPage::SAVED_HOOK );
	}
}
