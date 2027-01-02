<?php
/**
 * Every WordPress entry point the product promises, driven through the hook it attaches on a real
 * WordPress: comments (CommentGuardTest), login (LoginGuardTest), registration, lost password, the
 * own-form filter, WooCommerce checkout and the five form plugins.
 *
 * The unit suite proves each guard's decision with doubles; this file proves the guards the plugin
 * actually attaches at boot reach the real pipeline, return the platform's rejection and write the
 * decision row with the right `kind` — the column the decision log screen prints.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Tests\Support\PluginPresence;
use WP_Error;

/**
 * One real hook per promised entry point.
 */
final class EntryPointsTest extends WordPressTestCase {

	/**
	 * Spam that clears the default block threshold and names a disposable domain.
	 *
	 * @var string
	 */
	public const SPAM_TEXT = 'Buy cheap viagra casino online payday loan http://spam-one.example http://spam-two.example http://spam-three.example';

	/**
	 * Schema in place, a browser-like visitor and a public address.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();

		$_SERVER['REMOTE_ADDR']     = '203.0.113.77';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0 Safari/537.36';
	}

	/**
	 * Registration: a disposable address is refused and recorded as `registration`.
	 *
	 * @return void
	 */
	public function test_the_registration_entry_point_refuses_spam_and_allows_a_human(): void {
		// A bot fills the hidden honeypot field; a human posts the form without it.
		$_POST = array( 'antispam_hp' => 'http://spam.example' );

		try {
			$blocked = \apply_filters( 'registration_errors', new WP_Error(), 'bot', 'bot@mailinator.com' );
		} finally {
			$_POST = array();
		}

		self::assertInstanceOf( WP_Error::class, $blocked );
		self::assertContains( 'antispam_blocked', $blocked->get_error_codes(), 'registration spam was not refused' );
		self::assertSame(
			array(
				'kind'   => 'registration',
				'action' => 'block',
			),
			$this->latestDecision()
		);

		$clean = \apply_filters( 'registration_errors', new WP_Error(), 'reader', 'reader@example.org' );

		self::assertInstanceOf( WP_Error::class, $clean );
		self::assertFalse( $clean->has_errors(), 'a clean registration was refused' );
		self::assertCount( 1, $this->decisions(), 'the clean registration wrote a decision row' );
	}

	/**
	 * Lost password: a disposable address never reaches the mailer and is recorded as `contact_form`.
	 *
	 * @return void
	 */
	public function test_the_lost_password_entry_point_refuses_spam_and_allows_a_human(): void {
		// A disposable domain (55) from a Tor exit (45) clears the block threshold; neither alone does.
		$_SERVER['REMOTE_ADDR'] = '100.42.29.161';

		$bot             = new \WP_User( 1 );
		$bot->user_email = 'reset@mailinator.com';

		$blocked = \apply_filters( 'lostpassword_errors', new WP_Error(), $bot );

		self::assertInstanceOf( WP_Error::class, $blocked );
		self::assertContains( 'antispam_blocked', $blocked->get_error_codes(), 'a password-reset spam request was not refused' );
		self::assertSame(
			array(
				'kind'   => 'contact_form',
				'action' => 'block',
			),
			$this->latestDecision()
		);

		$_SERVER['REMOTE_ADDR'] = '203.0.113.77';

		$human             = new \WP_User( 1 );
		$human->user_email = 'reader@example.org';

		$clean = \apply_filters( 'lostpassword_errors', new WP_Error(), $human );

		self::assertInstanceOf( WP_Error::class, $clean );
		self::assertFalse( $clean->has_errors(), 'a clean password-reset request was refused' );
		self::assertCount( 1, $this->decisions(), 'the clean password reset wrote a decision row' );
	}

	/**
	 * Own forms: the documented `antispam_judge` filter blocks spam and logs it as `contact_form`.
	 *
	 * @return void
	 */
	public function test_the_own_form_entry_point_returns_block_and_allows_a_human(): void {
		$blocked = \apply_filters(
			'antispam_judge',
			array(),
			array(
				'message' => self::SPAM_TEXT,
				'email'   => 'bot@mailinator.com',
			),
			'contact_form'
		);

		self::assertIsArray( $blocked );
		self::assertSame( 'block', $blocked['action'] );
		self::assertTrue( $blocked['blocked'] );
		self::assertNotSame( array(), $blocked['reasons'] );
		self::assertSame(
			array(
				'kind'   => 'contact_form',
				'action' => 'block',
			),
			$this->latestDecision()
		);

		$clean = \apply_filters(
			'antispam_judge',
			array(),
			array(
				'message' => 'Hello, I have a question about the delivery.',
				'email'   => 'reader@example.org',
			),
			'contact_form'
		);

		self::assertIsArray( $clean );
		self::assertSame( 'allow', $clean['action'] );
		self::assertFalse( $clean['blocked'] );
		self::assertCount( 1, $this->decisions(), 'the clean own-form submission wrote a decision row' );
	}

	/**
	 * Contact Form 7's hook is attached at boot even without the plugin, and blocks spam.
	 *
	 * @return void
	 */
	public function test_the_contact_form_7_hook_blocks_spam(): void {
		if ( PluginPresence::loaded( 'contact-form-7' ) ) {
			self::markTestSkipped( 'CF7 is installed: FormPluginsTest submits a real CF7 form through the same hook.' );
		}

		$spam = new class() {
			/**
			 * Posted CF7 fields.
			 *
			 * @return array<string,string>
			 */
			public function get_posted_data(): array {
				return array(
					'your-email'   => 'bot@mailinator.com',
					'your-message' => EntryPointsTest::SPAM_TEXT,
				);
			}
		};

		self::assertTrue( \apply_filters( 'wpcf7_spam', false, $spam ), 'CF7 spam was not flagged' );
		self::assertSame(
			array(
				'kind'   => 'contact_form',
				'action' => 'block',
			),
			$this->latestDecision()
		);

		$clean = new class() {
			/**
			 * Posted CF7 fields.
			 *
			 * @return array<string,string>
			 */
			public function get_posted_data(): array {
				return array(
					'your-email'   => 'reader@example.org',
					'your-message' => 'Hello, I have a question.',
				);
			}
		};

		self::assertFalse( \apply_filters( 'wpcf7_spam', false, $clean ), 'clean CF7 submission was flagged' );
	}

	/**
	 * WPForms' action is attached at boot and records a blocked submission as `contact_form`.
	 *
	 * @return void
	 */
	public function test_the_wpforms_hook_blocks_spam(): void {
		\do_action(
			'wpforms_process',
			array(
				array(
					'name'  => 'Email',
					'value' => 'bot@mailinator.com',
				),
				array(
					'name'  => 'Your Message',
					'value' => self::SPAM_TEXT,
				),
			),
			array(),
			array( 'id' => 4242 )
		);

		self::assertSame(
			array(
				'kind'   => 'contact_form',
				'action' => 'block',
			),
			$this->latestDecision()
		);
	}

	/**
	 * Gravity Forms' filter is attached at boot and marks a spam entry as spam.
	 *
	 * @return void
	 */
	public function test_the_gravity_forms_hook_marks_spam(): void {
		$entry = array(
			'email'   => 'bot@mailinator.com',
			'message' => self::SPAM_TEXT,
		);

		self::assertTrue(
			(bool) \apply_filters( 'gform_entry_is_spam', false, array(), $entry ), // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Gravity Forms' own hook name.
			'Gravity Forms spam was not marked'
		);
		self::assertSame(
			array(
				'kind'   => 'contact_form',
				'action' => 'block',
			),
			$this->latestDecision()
		);

		self::assertFalse(
			(bool) \apply_filters(
				'gform_entry_is_spam', // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Gravity Forms' own hook name.
				false,
				array(),
				array(
					'email'   => 'reader@example.org',
					'message' => 'Hello, I have a question.',
				)
			),
			'a clean Gravity Forms entry was marked as spam'
		);
	}

	/**
	 * Fluent Forms' validation filter is attached at boot and returns a rejection message.
	 *
	 * @return void
	 */
	public function test_the_fluent_forms_hook_returns_a_message(): void {
		$blocked = \apply_filters(
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Fluent Forms' own hook name.
			'fluentform/validate_input_item_input_text',
			array(),
			array( 'name' => 'message' ),
			array(
				'message' => self::SPAM_TEXT,
				'email'   => 'bot@mailinator.com',
			),
			null,
			'message'
		);

		self::assertIsString( $blocked, 'Fluent Forms got no rejection message from the guard' );
		self::assertNotSame( '', $blocked );
		self::assertSame(
			array(
				'kind'   => 'contact_form',
				'action' => 'block',
			),
			$this->latestDecision()
		);

		$clean = \apply_filters(
			// phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Fluent Forms' own hook name.
			'fluentform/validate_input_item_input_text',
			array(),
			array( 'name' => 'message' ),
			array(
				'message' => 'Hello, I have a question.',
				'email'   => 'reader@example.org',
			),
			null,
			'message'
		);

		self::assertSame( array(), $clean, 'a clean Fluent Forms field was rejected' );
	}

	/**
	 * Elementor Pro's validation action is attached at boot and adds an error to the record.
	 *
	 * @return void
	 */
	public function test_the_elementor_pro_hook_adds_a_validation_error(): void {
		$record = new class() {
			/**
			 * Collected errors.
			 *
			 * @var list<string>
			 */
			public array $errors = array();

			/**
			 * Form fields.
			 *
			 * @param string $key Record section to read.
			 * @return array<string,array<string,string>>
			 */
			public function get( string $key ): array {
				return 'fields' === $key ? array(
					'email'   => array(
						'id'    => 'email',
						'value' => 'bot@mailinator.com',
					),
					'message' => array(
						'id'    => 'message',
						'value' => EntryPointsTest::SPAM_TEXT,
					),
				) : array();
			}

			/**
			 * Adds an error.
			 *
			 * @param string $key Error key.
			 * @param string $message Message.
			 * @return void
			 */
			public function add_error( string $key, string $message ): void {
				unset( $message );
				$this->errors[] = $key;
			}
		};

		\do_action( 'elementor_pro/forms/validation', $record, null, null ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Elementor Pro's own hook name.

		self::assertSame( array( 'antispam_blocked' ), $record->errors, 'Elementor Pro got no validation error from the guard' );
		self::assertSame(
			array(
				'kind'   => 'contact_form',
				'action' => 'block',
			),
			$this->latestDecision()
		);
	}

	/**
	 * WooCommerce checkout's hook is attached at boot and records the blocked checkout as `checkout`.
	 *
	 * @return void
	 */
	public function test_the_woocommerce_checkout_hook_blocks_spam(): void {
		if ( function_exists( 'WC' ) && null === WC()->session ) {
			WC()->session = new \WC_Session_Handler();
			WC()->session->init();
		}

		\do_action(
			'woocommerce_after_checkout_validation',
			array(
				'billing_email'  => 'bot@mailinator.com',
				'order_comments' => self::SPAM_TEXT,
				'antispam_hp'    => 'http://spam.example',
			),
			null
		);

		self::assertSame(
			array(
				'kind'   => 'checkout',
				'action' => 'block',
			),
			$this->latestDecision()
		);
	}

	/**
	 * Decision rows, newest first.
	 *
	 * @return list<array<string,mixed>>
	 */
	private function decisions(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT kind, action FROM %i ORDER BY id DESC', MigrationRunner::table( 'decisions' ) ),
			ARRAY_A
		);

		return \is_array( $rows ) ? $rows : array();
	}

	/**
	 * The newest decision as `kind`/`action`, or null when nothing was recorded.
	 *
	 * @return array{kind:string,action:string}|null
	 */
	private function latestDecision(): ?array {
		$row = $this->decisions()[0] ?? null;

		if ( ! \is_array( $row ) ) {
			return null;
		}

		return array(
			'kind'   => (string) ( $row['kind'] ?? '' ),
			'action' => (string) ( $row['action'] ?? '' ),
		);
	}
}
