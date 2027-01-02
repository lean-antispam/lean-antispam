<?php
/**
 * T6.23 — the third-party integration hooks on a real WordPress (docs/TESTING-FREE-PAID.md GAP-2/3).
 *
 * The unit suite proves each guard's decision with doubles; what it cannot prove is that the plugin
 * really attaches them — a guard that nobody registers passes every unit test and protects nothing.
 * WooCommerce, Contact Form 7, WPForms, Gravity Forms, Fluent Forms and Elementor Pro are not
 * installed in this environment, so the hook names are checked on real WordPress and the guards are
 * fired the way an inactive plugin's hook would be: they must stay inert.
 *
 * The end-to-end half (a real WooCommerce order with HPOS on and off, a real form submission) needs
 * those plugins installed, which is the compatibility-matrix job (docs/TESTING.md T12).
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Tests\Support\PluginPresence;

/**
 * Hooks the plugin promises to answer, and the filters that must pass a clean value through untouched.
 */
final class PluginHooksTest extends WordPressTestCase {

	/**
	 * The base class drops the plugin's tables between tests; the guards query them on any hook, so
	 * this suite installs its own schema the way a site would.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();
	}

	/**
	 * Hook name => guard that owns it.
	 *
	 * @return array<string,string>
	 */
	private function integrationHooks(): array {
		return array(
			'woocommerce_after_checkout_validation'     => 'WooCheckoutGuard',
			'wpcf7_spam'                                => 'ContactForm7Guard',
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Elementor Pro's own hook name.
			'elementor_pro/forms/validation'            => 'ElementorFormsGuard',
			'wpforms_process'                           => 'WpFormsGuard',
			'gform_entry_is_spam'                       => 'GravityFormsGuard',
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Fluent Forms' own hook name.
			'fluentform/validate_input_item_input_text' => 'FluentFormsGuard',
		);
	}

	/**
	 * Every integration hook is attached at boot, whether or not its plugin is installed.
	 *
	 * WordPress makes hooks for an inactive plugin inert for free, so registering unconditionally is
	 * what makes the integration work the moment a site owner activates the other plugin.
	 *
	 * @return void
	 */
	public function test_third_party_hooks_are_registered_at_boot(): void {
		foreach ( $this->integrationHooks() as $hook => $guard ) {
			$attached = \has_filter( $hook );

			self::assertNotFalse( $attached, $guard . ' never registered ' . $hook );
		}
	}

	/**
	 * The documented `antispam_judge` filter (F-13) is attached at boot and scores a custom form.
	 *
	 * @return void
	 */
	public function test_the_own_form_hook_is_registered_and_returns_a_verdict(): void {
		self::assertNotFalse( \has_filter( 'antispam_judge' ), 'the documented own-form hook is never registered' );

		$verdict = \apply_filters( 'antispam_judge', array(), array( 'content' => 'a normal message' ), 'comment' );

		self::assertIsArray( $verdict );
		self::assertArrayHasKey( 'action', $verdict );
		self::assertArrayHasKey( 'score', $verdict );
		self::assertArrayHasKey( 'reasons', $verdict );
		self::assertArrayHasKey( 'blocked', $verdict );
		self::assertSame( 'allow', $verdict['action'] );
	}

	/**
	 * With the plugin absent each filter returns what it was given: no fatal, no blocked visitor.
	 *
	 * @return void
	 */
	public function test_guards_are_inert_without_their_plugin(): void {
		if ( PluginPresence::loaded( 'contact-form-7' ) || PluginPresence::loaded( 'fluentform' ) ) {
			self::markTestSkipped( 'The real plugin is installed in this WordPress, so its own callbacks answer these hooks; FormPluginsTest drives them.' );
		}

		self::assertFalse( (bool) \apply_filters( 'wpcf7_spam', false, null ) );
		self::assertTrue( (bool) \apply_filters( 'wpcf7_spam', true, null ), 'a plugin that already flagged spam keeps its flag' );
		self::assertFalse( (bool) \apply_filters( 'gform_entry_is_spam', false, array(), array() ) );
		self::assertTrue( (bool) \apply_filters( 'gform_entry_is_spam', true, array(), array() ) );
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Fluent Forms' own hook name.
		self::assertSame( array(), \apply_filters( 'fluentform/validate_input_item_input_text', array(), array(), array() ) );
	}

	/**
	 * A WooCommerce checkout with nothing in it is not blocked and raises no notice.
	 *
	 * @return void
	 */
	public function test_a_bare_woocommerce_checkout_validation_is_harmless(): void {
		if ( PluginPresence::loaded( 'woocommerce' ) ) {
			self::markTestSkipped( 'WooCommerce is installed: its own checkout callback would answer this hook (WooCommerceHposTest drives it).' );
		}

		\do_action( 'woocommerce_after_checkout_validation', array(), null );

		self::assertTrue( true, 'the guard must not throw when WooCommerce is not installed' );
	}

	/**
	 * WPForms and Elementor both call their hook with an empty payload when no form was submitted.
	 *
	 * @return void
	 */
	public function test_empty_form_payloads_are_harmless(): void {
		if ( PluginPresence::loaded( 'wpforms-lite' ) ) {
			self::markTestSkipped( 'WPForms is installed: its own handlers answer this hook (FormPluginsTest drives them).' );
		}

		\do_action( 'wpforms_process', array(), array(), array() );
		// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Elementor Pro's own hook name.
		\do_action( 'elementor_pro/forms/validation', null, null, null );

		self::assertTrue( true, 'guards must tolerate the empty payloads an inactive plugin produces' );
	}
}
