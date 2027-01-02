<?php
/**
 * The form plugins on a real WordPress (GAP-3): what actually happens when a visitor submits.
 *
 * `PluginHooksTest` proves the guard is attached; this file proves the guard is reached by the
 * plugin's own pipeline and that its answer changes the outcome — a CF7 submission ends up `spam`,
 * a WPForms entry carries a header error, a Fluent Forms field comes back with the message. Those
 * three are the free plugins on wordpress.org; Gravity Forms and Elementor Pro are paid and stay a
 * skip unless their files are installed (tests/Support/PluginPresence.php).
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\ContactForm7Guard;
use AntiSpam\Platform\WordPress\Hook\FluentFormsGuard;
use AntiSpam\Platform\WordPress\Hook\WpFormsGuard;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\PhraseDetector;
use AntiSpam\Tests\Support\PluginPresence;
use AntiSpam\Tests\Support\RecordingEventDispatcher;

/**
 * One test per free form plugin, driven through the plugin's own submission path.
 */
final class FormPluginsTest extends WordPressTestCase {

	/**
	 * Schema in place; the plugins themselves are loaded by the integration bootstrap.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();
	}

	/**
	 * A CF7 submission whose body carries the phrase the pipeline blocks ends as spam.
	 *
	 * @return void
	 */
	public function test_a_contact_form_7_submission_is_marked_spam(): void {
		PluginPresence::skipUnless( $this, 'contact-form-7' );

		$guard = new ContactForm7Guard(
			$this->pipeline(),
			new WpRequestFactory( new SystemClock() ),
			new WpTranslator( 'lean-antispam' ),
			new RecordingEventDispatcher()
		);

		$guard->register();

		$form = \WPCF7_ContactForm::get_template(
			array(
				'title'  => 'Antispam test form',
				'locale' => 'en_US',
			)
		);
		$form->set_properties(
			array(
				'form' => '<p>[text* your-name] [email* your-email] [textarea your-message] [submit "Send"]</p>',
			)
		);
		$saved = $form->save();

		self::assertIsInt( $saved, 'CF7 did not store the form' );

		$clean = $this->cf7_submit( $saved, 'a perfectly ordinary enquiry' );

		self::assertNotSame( 'spam', $clean['status'] ?? '', 'a clean CF7 submission was flagged' );

		$spam = $this->cf7_submit( $saved, 'buy cheap pills at http://spam.example now' );

		self::assertSame( 'spam', $spam['status'] ?? '', 'CF7 accepted a submission the guard blocked' );
	}

	/**
	 * WPForms: the entry the plugin would process gets a header error, so nothing is sent.
	 *
	 * @return void
	 */
	public function test_a_wpforms_entry_carries_the_guard_error(): void {
		PluginPresence::skipUnless( $this, 'wpforms-lite' );

		$guard = new WpFormsGuard(
			$this->pipeline(),
			new WpRequestFactory( new SystemClock() ),
			new WpTranslator( 'lean-antispam' ),
			new RecordingEventDispatcher()
		);

		$guard->register();

		// WPForms builds its process object on `objects()`; the guard attaches an error to it.
		/**
		 * WPForms instance. Narrowed for the analysis: `wpforms()` is documented as mixed because the
		 * guard checks it at runtime.
		 *
		 * @var \WPForms_Lite_Instance $wpforms
		 */
		$wpforms = \wpforms();

		$wpforms->objects();

		$process = $wpforms->obj( 'process' );

		self::assertInstanceOf( \WPForms_Process::class, $process, 'WPForms built no process object' );

		$process->errors = array();

		$fields = array(
			array(
				'name'  => 'Your Name',
				'value' => 'Visitor',
			),
			array(
				'name'  => 'Email',
				'value' => 'visitor@example.org',
			),
			array(
				'name'  => 'Your Message',
				'value' => 'buy cheap pills at http://spam.example',
			),
		);

		\do_action( 'wpforms_process', $fields, array(), array( 'id' => 4242 ) );

		$errors = $this->wpformsErrors();

		self::assertArrayHasKey( 4242, $errors, 'WPForms got no error from the guard' );
		self::assertNotSame( '', $errors[4242]['header'] ?? '', 'WPForms got no header error from the guard' );
	}

	/**
	 * Fluent Forms: the field validator returns the guard's message on a blocked submission.
	 *
	 * @return void
	 */
	public function test_a_fluent_forms_field_is_rejected_with_the_guard_message(): void {
		PluginPresence::skipUnless( $this, 'fluentform' );

		$guard = new FluentFormsGuard(
			$this->pipeline(),
			new WpRequestFactory( new SystemClock() ),
			new WpTranslator( 'lean-antispam' ),
			new RecordingEventDispatcher()
		);

		$guard->register();

		$clean = \apply_filters(
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Fluent Forms' own hook name.
			'fluentform/validate_input_item_input_text',
			array(),
			array( 'name' => 'message' ),
			array(
				'message' => 'hello, I have a question',
				'email'   => 'visitor@example.org',
			),
			null,
			'message'
		);

		self::assertSame( array(), $clean, 'a clean Fluent Forms field was rejected' );

		$blocked = \apply_filters(
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Fluent Forms' own hook name.
			'fluentform/validate_input_item_input_text',
			array(),
			array( 'name' => 'message' ),
			array(
				'message' => 'buy cheap pills at http://spam.example',
				'email'   => 'visitor@example.org',
			),
			null,
			'message'
		);

		self::assertIsString( $blocked, 'Fluent Forms got no rejection message from the guard' );
		self::assertNotSame( '', $blocked );
	}

	/**
	 * Gravity Forms and Elementor Pro are paid and usually absent: the suites skip, they do not fail.
	 *
	 * @return void
	 */
	public function test_the_paid_form_plugins_are_optional(): void {
		self::assertTrue( true );

		if ( PluginPresence::loaded( 'gravityforms' ) ) {
			self::assertTrue( \has_filter( 'gform_entry_is_spam' ) ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Gravity Forms' own hook name.
		} else {
			self::markTestSkipped( 'Gravity Forms is not installed in this WordPress.' );
		}
	}

	/**
	 * What WPForms holds as the current entry's errors, read fresh so no narrowed type sticks.
	 *
	 * @return array<int|string, array<string,string>>
	 */
	private function wpformsErrors(): array {
		/**
		 * WPForms instance, narrowed for the analysis.
		 *
		 * @var \WPForms_Lite_Instance $wpforms
		 */
		$wpforms = \wpforms();
		$process = $wpforms->obj( 'process' );

		return $process instanceof \WPForms_Process ? $process->errors : array();
	}

	/**
	 * Runs one CF7 submission the way a browser does: posted fields, then `submit()`.
	 *
	 * @param int    $form_id Form post id.
	 * @param string $message Message field.
	 * @return array<string,mixed> CF7 result.
	 */
	private function cf7_submit( int $form_id, string $message ): array {
		$form = \WPCF7_ContactForm::get_instance( $form_id );

		self::assertInstanceOf( \WPCF7_ContactForm::class, $form, 'CF7 did not load the stored form' );

		// CF7 has its own spam heuristics, and an empty User-Agent is one of them ("User-Agent string
		// is unnaturally short"). The visitor this test pretends to be is a browser.
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';

		$_POST = array(
			'_wpcf7'          => (string) $form_id,
			'_wpcf7_version'  => \WPCF7_VERSION,
			'_wpcf7_unit_tag' => 'wpcf7-f' . $form_id . '-o1',
			'your-name'       => 'Visitor',
			'your-email'      => 'visitor@example.org',
			'your-message'    => $message,
		);

		// CF7 keeps one submission per request; the next one starts by forgetting the last.
		$instance = new \ReflectionProperty( \WPCF7_Submission::class, 'instance' );
		$instance->setAccessible( true );
		$instance->setValue( null, null );

		return $form->submit( array( 'skip_mail' => true ) );
	}

	/**
	 * The pipeline the site boots, with one phrase detector standing in for the scoring stack.
	 *
	 * @return Pipeline
	 */
	private function pipeline(): Pipeline {
		return Pipeline::withDetectors(
			array( new PhraseDetector( DetectorKey::fromString( 'test.flagged' ), 'spam.example' ) ),
			DecisionPolicy::defaults()
		);
	}
}
