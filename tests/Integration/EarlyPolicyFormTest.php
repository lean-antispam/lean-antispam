<?php
/**
 * The early-layer policy screen against a real WordPress: the form actually saves what it shows.
 *
 * The bug this pins: `wp-admin/options.php` saves only the options *registered* in the page's group,
 * and the policy's fields were posted at the top level (`antispam_early_policy`, `antispam_early[…]`)
 * while the only registered option is `antispam_settings`. Nothing reached the sanitizer, so "Save"
 * and every `+` did nothing — and unit tests could not see it, because they call `save()` directly.
 *
 * Each test therefore posts the way `options.php` reads: the registered option's array goes through
 * `update_option()`, which runs the group's sanitizer and fires `antispam_settings_saved`.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\EntitlementRegistry;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Pro\EarlySection;
use AntiSpam\Pro\PlanTable;

/**
 * What the owner types on the screen is what the option holds after the POST.
 */
final class EarlyPolicyFormTest extends WordPressTestCase {

	/**
	 * The option name the form's fields must be nested under.
	 */
	private const OPTION = WpSettingsRepository::OPTION;

	/**
	 * Group nonce and the screen's registrations, as `admin_init` makes them.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		EntitlementRegistry::declareRows( PlanTable::rows() );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		( new SettingsPage( new WpSettingsRepository(), new WpTranslator( 'lean-antispam' ) ) )->registerSetting();
		$this->section()->register();
	}

	/**
	 * Posted data does not outlive the test.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		$_POST = array();

		parent::tear_down();
	}

	/**
	 * Every field the card renders belongs to the registered option, or `options.php` drops it.
	 *
	 * @return void
	 * @throws \Throwable When the render throws.
	 */
	public function test_every_field_is_posted_inside_the_registered_option(): void {
		\update_option(
			self::OPTION,
			array(
				SettingKey::EarlyPolicy->value => '{"enabled":true,"routes":[{"path":"/checkout","limit":5,"window":60}],"ips":["203.0.113.0/24"],"bots":{"deny":["bytespider"]}}',
			)
		);

		try {
			\ob_start();
			$this->section()->render();
			$html = (string) \ob_get_clean();
		} catch ( \Throwable $exception ) {
			\ob_end_clean();

			throw $exception;
		}

		\preg_match_all( '/name="([^"]+)"/', $html, $matches );

		$names = $matches[1];

		self::assertNotSame( array(), $names, 'the card rendered no fields at all' );

		foreach ( $names as $name ) {
			self::assertStringStartsWith(
				self::OPTION . '[',
				$name,
				'options.php ignores a field that is not inside the registered option: ' . $name
			);
		}
	}

	/**
	 * Ticking the switches and filling the route row saves both — the two things the screen promises.
	 *
	 * @return void
	 */
	public function test_the_switches_and_a_new_route_are_saved(): void {
		$this->submit(
			self::OPTION . '[antispam_early][enabled]=1'
			. '&' . self::OPTION . '[antispam_early][hardMode]=1'
			. '&' . self::OPTION . '[antispam_early][routes][0][path]=/checkout'
			. '&' . self::OPTION . '[antispam_early][routes][0][limit]=5'
			. '&' . self::OPTION . '[antispam_early][routes][0][window]=60'
		);

		$stored = $this->stored();

		self::assertTrue( $stored['enabled'] ?? false, 'the policy switch did not save' );
		self::assertTrue( $stored['hardMode'] ?? false, 'the hard-mode switch did not save' );
		self::assertSame( '/checkout', $stored['routes'][0]['path'] ?? '', 'the new route row did not save' );
		self::assertSame( 5, $stored['routes'][0]['limit'] ?? 0 );
		self::assertSame( 60, $stored['routes'][0]['window'] ?? 0 );
	}

	/**
	 * A `+` next to an address or a bot marker is the same submit as the save button.
	 *
	 * @return void
	 */
	public function test_the_plus_button_adds_addresses_and_bots(): void {
		$this->submit(
			self::OPTION . '[antispam_early][push][ips]=1'
			. '&' . self::OPTION . '[antispam_early][add][ips]=203.0.113.0/24,198.51.100.7'
			. '&' . self::OPTION . '[antispam_early][push][bots_deny]=1'
			. '&' . self::OPTION . '[antispam_early][add][bots_deny]=bytespider'
		);

		$stored = $this->stored();

		self::assertSame( array( '203.0.113.0/24', '198.51.100.7' ), $stored['ips'] ?? array() );
		self::assertSame( array( 'bytespider' ), $stored['bots']['deny'] ?? array() );
	}

	/**
	 * The second `+` works too: after the first save the stored document carries `\/` (WordPress's
	 * `wp_json_encode()`), and the screen posts those bytes back untouched — a second unslash inside
	 * the sanitizer turned them into `/`, made the untouched textarea look edited, and threw the new
	 * address away (ADR-262).
	 *
	 * @return void
	 */
	public function test_a_second_plus_adds_after_the_screen_has_drawn_the_escaped_document(): void {
		$this->submit(
			self::OPTION . '[antispam_early][push][ips]=1'
			. '&' . self::OPTION . '[antispam_early][add][ips]=' . \rawurlencode( '203.0.113.0/24' )
		);

		$stored = ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString();

		self::assertStringContainsString( '\\/', $stored, 'the stored document escapes slashes, like wp_json_encode() does' );

		$this->submit(
			self::OPTION . '[antispam_early_policy]=' . \rawurlencode( $stored )
			. '&' . self::OPTION . '[antispam_early][rendered]=' . \rawurlencode( \hash( 'sha256', $stored ) )
			. '&' . self::OPTION . '[antispam_early][push][allowIps]=1'
			. '&' . self::OPTION . '[antispam_early][add][allowIps]=' . \rawurlencode( '198.51.100.7' )
		);

		$doc = $this->stored();

		self::assertSame( array( '203.0.113.0/24' ), $doc['ips'] ?? array(), 'the first address was lost' );
		self::assertSame( array( '198.51.100.7' ), $doc['allowIps'] ?? array(), 'the untouched document ate the second address' );
	}

	/**
	 * An address that is neither an IP nor a CIDR is refused on the real settings path — the stored
	 * policy stays and the owner gets a settings error instead of a silent no-op.
	 *
	 * @return void
	 */
	public function test_an_invalid_address_is_refused_and_nothing_is_stored(): void {
		\update_option( self::OPTION, array( SettingKey::EarlyPolicy->value => '{"enabled":true}' ) );

		$this->submit(
			self::OPTION . '[antispam_early][enabled]=1'
			. '&' . self::OPTION . '[antispam_early][push][ips]=1'
			. '&' . self::OPTION . '[antispam_early][add][ips]=' . \rawurlencode( '203.0.113.999' )
		);

		self::assertSame( array(), $this->stored()['ips'] ?? array(), 'an invalid address reached the policy' );

		$codes = \array_map( static fn ( array $error ): string => $error['code'], \get_settings_errors() );

		self::assertContains( 'antispam_early_policy', $codes, 'the refusal said nothing' );
	}

	/**
	 * A chip's `×` removes that one entry and keeps the rest of the policy.
	 *
	 * @return void
	 */
	public function test_removing_a_chip_leaves_the_other_entries_alone(): void {
		\update_option(
			self::OPTION,
			array(
				SettingKey::EarlyPolicy->value => '{"ips":["203.0.113.0/24","198.51.100.7"],"allowIps":["192.0.2.1"]}',
			)
		);

		$this->submit( self::OPTION . '[antispam_early][remove][ips][0]=1' );

		$stored = $this->stored();

		self::assertSame( array( '198.51.100.7' ), $stored['ips'] ?? array() );
		self::assertSame( array( '192.0.2.1' ), $stored['allowIps'] ?? array() );
	}

	/**
	 * Pressing `+` with nothing typed writes nothing and says so — it is not a silent no-op.
	 *
	 * @return void
	 */
	public function test_an_empty_plus_writes_nothing_and_warns(): void {
		\update_option( self::OPTION, array( SettingKey::EarlyPolicy->value => '{"enabled":true}' ) );

		$this->submit(
			self::OPTION . '[antispam_early][enabled]=1'
			. '&' . self::OPTION . '[antispam_early][push][ips]=1'
			. '&' . self::OPTION . '[antispam_early][add][ips]='
		);

		self::assertSame( array(), $this->stored()['ips'] ?? array() );

		$codes = \array_map( static fn ( array $error ): string => $error['code'], \get_settings_errors() );

		self::assertContains( 'antispam_early_add', $codes, 'an empty + said nothing' );
	}

	/**
	 * A pasted document that does not parse never replaces the stored policy, and is kept for the
	 * next render instead of being thrown away.
	 *
	 * @return void
	 */
	public function test_a_broken_document_keeps_the_previous_policy(): void {
		\update_option( self::OPTION, array( SettingKey::EarlyPolicy->value => '{"enabled":true}' ) );

		$this->submit( self::OPTION . '[antispam_early_policy]={"nonsense":true}' );

		self::assertTrue( $this->stored()['enabled'] ?? false, 'a refused document overwrote the policy' );

		$draft = \get_transient( 'antispam_early_draft_' . \get_current_user_id() );

		self::assertIsArray( $draft, 'the refused submission was not kept for the next render' );

		$codes = \array_map( static fn ( array $error ): string => $error['code'], \get_settings_errors() );

		self::assertContains( 'antispam_early_policy', $codes );
	}

	/**
	 * The textarea travels with every submit; an untouched one must not outrank the `+` the admin
	 * pressed (ADR-262).
	 *
	 * @return void
	 */
	public function test_a_plus_works_while_the_textarea_carries_the_old_document(): void {
		$json = '{"enabled":true}';

		\update_option( self::OPTION, array( SettingKey::EarlyPolicy->value => $json ) );

		$this->submit(
			self::OPTION . '[antispam_early_policy]=' . \rawurlencode( $json )
			. '&' . self::OPTION . '[antispam_early][rendered]=' . \hash( 'sha256', $json )
			. '&' . self::OPTION . '[antispam_early][push][ips]=1'
			. '&' . self::OPTION . '[antispam_early][add][ips]=203.0.113.0/24'
		);

		self::assertSame( array( '203.0.113.0/24' ), $this->stored()['ips'] ?? array(), 'the resubmitted document ate the new address' );
	}

	/**
	 * A document that really was edited still wins over the fields, as a paste from git must.
	 *
	 * @return void
	 */
	public function test_an_edited_document_still_wins_over_the_fields(): void {
		$drawn  = '{"enabled":true}';
		$edited = '{"enabled":false,"ips":["192.0.2.1"]}';

		\update_option( self::OPTION, array( SettingKey::EarlyPolicy->value => $drawn ) );

		$this->submit(
			self::OPTION . '[antispam_early_policy]=' . \rawurlencode( $edited )
			. '&' . self::OPTION . '[antispam_early][rendered]=' . \hash( 'sha256', $drawn )
			. '&' . self::OPTION . '[antispam_early][push][ips]=1'
			. '&' . self::OPTION . '[antispam_early][add][ips]=203.0.113.0/24'
		);

		$stored = $this->stored();

		self::assertFalse( $stored['enabled'] ?? true );
		self::assertSame( array( '192.0.2.1' ), $stored['ips'] ?? array(), 'the edited document lost to the fields' );
	}

	/**
	 * The reset button clears the stored policy through `options.php`, even though the untouched
	 * textarea still carries the document the screen drew (P5, ADR-266).
	 *
	 * @return void
	 */
	public function test_the_reset_button_clears_the_policy(): void {
		$drawn = '{"enabled":true,"ips":["192.0.2.1"]}';

		\update_option( self::OPTION, array( SettingKey::EarlyPolicy->value => $drawn ) );

		$this->submit(
			self::OPTION . '[antispam_early_policy]=' . \rawurlencode( $drawn )
			. '&' . self::OPTION . '[antispam_early][rendered]=' . \hash( 'sha256', $drawn )
			. '&' . self::OPTION . '[antispam_early][reset]=1'
		);

		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );
		self::assertSame( array(), $this->stored(), 'the policy is gone, not rewritten' );
	}

	/**
	 * The card under test, on the plan that sells the early-layer tuning.
	 *
	 * @return EarlySection
	 */
	private function section(): EarlySection {
		return new EarlySection(
			new WpSettingsRepository(),
			new WpTranslator( 'lean-antispam' ),
			Entitlement::of( Plan::Studio, LicenseStatus::Active, 10 )
		);
	}

	/**
	 * Posts a query string the way the browser would, then saves it the way `options.php` does.
	 *
	 * @param string $query Form fields, as `application/x-www-form-urlencoded`.
	 * @return void
	 */
	private function submit( string $query ): void {
		$posted = array();

		\wp_parse_str( $query, $posted );

		// The form's own hidden marker: without it the sanitizer treats the input as a repository
		// write and passes it through, which is not what `options.php` posts.
		$fields = \is_array( $posted[ self::OPTION ] ?? null ) ? $posted[ self::OPTION ] : array();

		$fields[ SettingsPage::FORM_MARKER ] = '1';
		$posted[ self::OPTION ]              = $fields;

		$_POST = $posted;

		// `wp-admin/options.php` reads the slashed `$_POST` and runs `wp_unslash()` before
		// `update_option()` — one slashing (WP's magic quotes) and one unslashing cancel out, so the
		// sanitizer receives the browser's value byte for byte. Calling `wp_unslash()` here as well
		// would strip backslashes the browser really sent (`\/` in the stored JSON) and hide a second
		// unslash inside the screen (ADR-262).
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test posts what `options.php` posts; the nonce is core's.
		$value = $_POST[ self::OPTION ] ?? array();

		\update_option( self::OPTION, $value );
	}

	/**
	 * The policy the option holds now, decoded.
	 *
	 * @return array<string,mixed>
	 */
	private function stored(): array {
		$raw = ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString();

		if ( '' === $raw ) {
			return array();
		}

		$decoded = \json_decode( $raw, true );

		return \is_array( $decoded ) ? $decoded : array();
	}
}
