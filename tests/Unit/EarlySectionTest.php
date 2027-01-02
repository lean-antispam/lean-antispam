<?php
/**
 * The early-layer policy screen: a form over the same document, never a second representation.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Pro\EarlySection;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * Adding an element is "fill the empty row and save", removing one is a submit button, and the
 * document is still the one the CLI and git carry (ADR-108, ADR-247).
 */
final class EarlySectionTest extends WordPressTestCase {

	/**
	 * Boots the JSON encoder the screen uses and the settings store.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_json_encode' )->alias( static fn ( $value ): string => (string) \json_encode( $value, \JSON_UNESCAPED_SLASHES ) );
		Functions\when( 'esc_textarea' )->alias( static fn ( string $text ): string => \htmlspecialchars( $text, \ENT_QUOTES ) );
	}

	/**
	 * The section under test, on the plan that sells the early-layer tuning.
	 *
	 * @return EarlySection
	 */
	private function section(): EarlySection {
		return new EarlySection(
			new WpSettingsRepository(),
			new WpTranslator(),
			Entitlement::of( Plan::Studio, LicenseStatus::Active, 10 )
		);
	}

	/**
	 * The stored document, decoded.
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

	/**
	 * The screen renders rows and chips for the stored document, and the document itself behind a
	 * disclosure — the same bytes the CLI moves.
	 *
	 * @return void
	 */
	public function test_the_screen_renders_rows_chips_and_the_document(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString(
				'{"enabled":true,"hardMode":true,"routes":[{"path":"/checkout","limit":5,"window":60}],"ips":["203.0.113.0/24"],"allowIps":["198.51.100.7"],"bots":{"deny":["bytespider"]}}'
			)
		);

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( 'las-row', $html, 'rows, not a table' );
		self::assertStringContainsString( 'name="' . self::field( EarlySection::FORM, 'routes', '0', 'path' ) . '"', $html );
		self::assertStringContainsString( 'value="/checkout"', $html );
		self::assertStringContainsString( 'name="' . self::field( EarlySection::FORM, 'routes', '1', 'path' ) . '"', $html, 'the empty row that adds a rule' );
		self::assertStringContainsString( 'name="' . self::field( EarlySection::FORM, 'remove', 'ips', '0' ) . '"', $html, 'a stored address is a chip with a remove button' );
		self::assertStringContainsString( '>203.0.113.0/24<', $html );
		self::assertStringContainsString( 'name="' . self::field( EarlySection::FORM, 'add', 'allowIps' ) . '"', $html );
		self::assertStringContainsString( 'las-pill--block', $html, 'the deny pill' );
		self::assertStringContainsString( '<details class="las-details">', $html );
		self::assertStringContainsString( 'name="' . self::field( EarlySection::FIELD ) . '"', $html );
	}

	/**
	 * The field name as the browser posts it: inside the option `options.php` saves (ADR-262).
	 *
	 * @param string ...$path Field path inside the option, one argument per bracket.
	 * @return string
	 */
	private static function field( string ...$path ): string {
		return WpSettingsRepository::OPTION . '[' . \implode( '][', $path ) . ']';
	}

	/**
	 * A stored value is escaped on output — a path is an owner-supplied string like any other.
	 *
	 * @return void
	 */
	public function test_a_path_with_markup_is_escaped(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString(
				(string) \json_encode(
					array(
						'routes' => array(
							array(
								'path'   => '/x"><script>',
								'limit'  => 1,
								'window' => 60,
							),
						),
					)
				)
			)
		);

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringNotContainsString( '<script>', $html );
		self::assertStringContainsString( '&lt;script&gt;', $html );
	}

	/**
	 * Filling the empty route row adds a rule; the rest of the policy is untouched.
	 *
	 * @return void
	 */
	public function test_a_filled_row_adds_a_route(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( '{"enabled":true,"routes":[{"path":"/checkout","limit":5,"window":60}]}' )
		);

		$this->section()->save(
			array(
				EarlySection::FIELD => '{"enabled":true,"routes":[{"path":"/checkout","limit":5,"window":60}]}',
				EarlySection::FORM  => array(
					'enabled' => '1',
					'routes'  => array(
						0 => array(
							'path'   => '/checkout',
							'limit'  => '5',
							'window' => '60',
						),
						1 => array(
							'path'   => '/cart',
							'limit'  => '3',
							'window' => '30',
						),
					),
				),
			)
		);

		$routes = $this->stored()['routes'] ?? array();

		self::assertCount( 2, $routes );
		self::assertSame( '/cart', $routes[1]['path'] );
		self::assertSame( 3, $routes[1]['limit'] );
	}

	/**
	 * A remove button drops that row; a blank row is not a rule.
	 *
	 * @return void
	 */
	public function test_a_removed_row_disappears_and_a_blank_row_is_ignored(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( '{"routes":[{"path":"/checkout","limit":5,"window":60},{"path":"/cart","limit":3,"window":30}]}' )
		);

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'routes' => array(
						0 => array(
							'path'   => '/checkout',
							'limit'  => '5',
							'window' => '60',
						),
						1 => array(
							'path'   => '/cart',
							'limit'  => '3',
							'window' => '30',
						),
						2 => array(
							'path'   => '',
							'limit'  => '0',
							'window' => '0',
						),
					),
					'remove' => array( 'routes' => array( 1 => '1' ) ),
				),
			)
		);

		$routes = $this->stored()['routes'] ?? array();

		self::assertCount( 1, $routes );
		self::assertSame( '/checkout', $routes[0]['path'] );
	}

	/**
	 * Addresses and bot markers: a chip can go, a pasted list can arrive, and unticking a box is off.
	 *
	 * @return void
	 */
	public function test_lists_are_added_and_removed_and_an_absent_box_is_off(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString(
				'{"enabled":true,"ips":["203.0.113.0/24","198.51.100.9"],"allowIps":["198.51.100.7"],"bots":{"deny":["bytespider"]}}'
			)
		);

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'add'    => array(
						'ips'       => '192.0.2.0/24, 192.0.2.7',
						'bots_deny' => 'semrushbot',
					),
					'remove' => array(
						'ips'       => array( 0 => '1' ),
						'bots_deny' => array( 0 => '1' ),
					),
				),
			)
		);

		$doc = $this->stored();

		self::assertFalse( $doc['enabled'], 'an absent checkbox is off' );
		self::assertSame( array( '198.51.100.9', '192.0.2.0/24', '192.0.2.7' ), $doc['ips'] );
		self::assertSame( array( '198.51.100.7' ), $doc['allowIps'], 'an untouched list stays as it was' );
		self::assertSame( array( 'semrushbot' ), $doc['bots']['deny'] );
	}

	/**
	 * A pasted document wins over the fields, so a paste from git is never softened by the screen.
	 *
	 * @return void
	 */
	public function test_an_edited_document_wins_over_the_fields(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( '{"enabled":true}' )
		);

		$this->section()->save(
			array(
				EarlySection::FIELD => '{"enabled":false,"ips":["192.0.2.1"]}',
				EarlySection::FORM  => array(
					'enabled' => '1',
					'routes'  => array(
						0 => array(
							'path'   => '/checkout',
							'limit'  => '5',
							'window' => '60',
						),
					),
				),
			)
		);

		$doc = $this->stored();

		self::assertFalse( $doc['enabled'] );
		self::assertSame( array( '192.0.2.1' ), $doc['ips'] );
		self::assertSame( array(), $doc['routes'], 'the fields lost to the document' );
	}

	/**
	 * A document the admin did not touch is not an edit: it posts with every `+` and every switch, and
	 * reading it as one would throw away the row that was just added (ADR-262).
	 *
	 * @return void
	 */
	public function test_an_untouched_document_does_not_outrank_the_fields(): void {
		$json = '{"enabled":true,"routes":[{"path":"/checkout","limit":5,"window":60}]}';

		( new WpSettingsRepository() )->set( SettingKey::EarlyPolicy, \AntiSpam\Core\Domain\SettingValue::fromString( $json ) );

		$this->section()->save(
			array(
				EarlySection::FIELD => $json,
				EarlySection::FORM  => array(
					'rendered' => \hash( 'sha256', $json ),
					'enabled'  => '1',
					'routes'   => array(
						0 => array(
							'path'   => '/checkout',
							'limit'  => '5',
							'window' => '60',
						),
						1 => array(
							'path'   => '/cart',
							'limit'  => '3',
							'window' => '30',
						),
					),
				),
			)
		);

		$doc = $this->stored();

		self::assertCount( 2, $doc['routes'] ?? array(), 'the resubmitted document overrode the new row' );
		self::assertSame( '/cart', $doc['routes'][1]['path'] ?? '' );
	}

	/**
	 * The real pipeline, not the stub: `wp_json_encode()` escapes `/` as `\/` in the stored bytes,
	 * and `options.php` unslashes the POST once before the sanitizer runs. The textarea posts those
	 * bytes back untouched, so a second `wp_unslash()` in the screen turned them into `/` and the
	 * untouched document looked edited — every `+` after the first was thrown away (ADR-262).
	 *
	 * @return void
	 */
	public function test_a_plus_still_adds_after_a_stored_route_with_escaped_slashes(): void {
		Functions\when( 'wp_json_encode' )->alias( static fn ( $value ): string => (string) \json_encode( $value ) );
		Functions\when( 'wp_unslash' )->alias( static fn ( $value ) => \is_string( $value ) ? \stripslashes( $value ) : $value );

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'routes' => array(
						0 => array(
							'path'   => '/checkout',
							'limit'  => '5',
							'window' => '60',
						),
					),
				),
			)
		);

		$stored = ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString();

		self::assertStringContainsString( '\\/', $stored, 'the stored document escapes slashes, like wp_json_encode() does' );

		// What the browser sends back next: the textarea and the `rendered` fingerprint exactly as
		// the screen drew them, next to an address added with `+`.
		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertSame( 1, \preg_match( '/<textarea[^>]*>(.*?)<\/textarea>/s', $html, $area ) );
		self::assertSame( 1, \preg_match( '/name="[^"]*\[rendered\]" value="([^"]+)"/', $html, $drawn ) );

		$posted = isset( $area[1] ) ? \html_entity_decode( $area[1], \ENT_QUOTES ) : '';
		$finger = $drawn[1] ?? '';

		$this->section()->save(
			array(
				EarlySection::FIELD => $posted,
				EarlySection::FORM  => array(
					'rendered' => $finger,
					'routes'   => array(
						0 => array(
							'path'   => '/checkout',
							'limit'  => '5',
							'window' => '60',
						),
						1 => array(
							'path'   => '',
							'limit'  => '',
							'window' => '',
						),
					),
					'push'     => array( 'ips' => '1' ),
					'add'      => array( 'ips' => '203.0.113.0/24' ),
				),
			)
		);

		$doc = $this->stored();

		self::assertSame( array( '203.0.113.0/24' ), $doc['ips'] ?? array(), 'the untouched document ate the new address' );
		self::assertSame(
			array(
				array(
					'path'   => '/checkout',
					'limit'  => 5,
					'window' => 60,
				),
			),
			$doc['routes'] ?? array()
		);
	}

	/**
	 * An invalid document is refused and the previous policy stays in force.
	 *
	 * @return void
	 */
	public function test_an_invalid_document_keeps_the_previous_policy(): void {
		$previous = '{"enabled":true,"ips":["192.0.2.1"]}';

		( new WpSettingsRepository() )->set( SettingKey::EarlyPolicy, \AntiSpam\Core\Domain\SettingValue::fromString( $previous ) );

		Functions\expect( 'add_settings_error' )->once();

		$this->section()->save( array( EarlySection::FIELD => '{"nonsense":true}' ) );

		self::assertSame( $previous, ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );
	}

	/**
	 * An invalid row is refused as a whole: no half-applied policy.
	 *
	 * @return void
	 */
	public function test_a_row_with_a_zero_limit_is_refused_and_nothing_is_stored(): void {
		Functions\expect( 'add_settings_error' )->once();

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'routes' => array(
						0 => array(
							'path'   => '/checkout',
							'limit'  => '0',
							'window' => '60',
						),
					),
				),
			)
		);

		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );
	}

	/**
	 * An empty document is how the policy is removed — the free defaults apply again.
	 *
	 * @return void
	 */
	public function test_an_empty_document_clears_the_policy(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( '{"enabled":true,"ips":["192.0.2.1"]}' )
		);

		$this->section()->save( array( EarlySection::FIELD => '' ) );

		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );
	}

	/**
	 * What the form stores is a document the engine reads back unchanged.
	 *
	 * @return void
	 */
	public function test_the_stored_document_parses_back_into_the_same_policy(): void {
		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'enabled'  => '1',
					'hardMode' => '1',
					'routes'   => array(
						0 => array(
							'path'   => '/checkout*',
							'limit'  => '5',
							'window' => '60',
						),
					),
					'add'      => array(
						'ips'        => '203.0.113.0/24',
						'allowIps'   => '198.51.100.7',
						'bots_deny'  => 'bytespider',
						'bots_allow' => 'googlebot',
					),
				),
			)
		);

		$parsed = EarlyPolicy::parse( ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );

		self::assertTrue( $parsed->isOk() );

		$policy = $parsed->unwrap();

		self::assertTrue( $policy->isEnabled() );
		self::assertTrue( $policy->isHardMode() );
		self::assertSame(
			array(
				'limit'  => 5,
				'window' => 60,
			),
			$policy->routeFor( '/checkout-thanks' )
		);
	}

	/**
	 * Each route row is a fieldset named by its rule number, the empty row is one "add" button, and
	 * the remove button says what it removes (docs/EARLY-POLICY-UI-PLAN.md P1, R2–R4).
	 *
	 * @return void
	 */
	public function test_a_rule_row_is_a_named_fieldset_with_real_buttons(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( '{"routes":[{"path":"/checkout","limit":5,"window":60}]}' )
		);

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( '<fieldset class="las-row">', $html );
		self::assertStringContainsString( '<legend class="las-row__legend">Rule 1</legend>', $html );
		self::assertStringContainsString( '<fieldset class="las-row las-row--new">', $html, 'the empty row is visibly a form' );
		self::assertStringContainsString( 'New route', $html );
		self::assertStringContainsString( 'name="' . self::field( EarlySection::FORM, 'routes', '1', 'add' ) . '" value="1"', $html, 'adding is a real submit button' );
		self::assertStringContainsString( 'aria-label="Remove Rule 1"', $html, 'the remove button names what it removes' );
		self::assertStringContainsString( 'formnovalidate', $html, 'removing never waits for another field to validate' );
		self::assertStringContainsString( 'aria-hidden="true"', $html, 'column names are decoration' );
		self::assertStringContainsString( 'name="' . self::field( EarlySection::FORM, 'push', 'ips' ) . '" value="1"', $html, 'lists add with a button too' );
	}

	/**
	 * The inputs carry labels, constraints and a row identity so a screen reader knows which rule a
	 * number belongs to (R3, R9).
	 *
	 * @return void
	 */
	public function test_route_inputs_carry_labels_and_native_constraints(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( '{"routes":[{"path":"/checkout","limit":5,"window":60}]}' )
		);

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( 'maxlength="191"', $html );
		self::assertStringContainsString( 'min="1" max="1000" inputmode="numeric"', $html );
		self::assertStringContainsString( 'min="1" max="3600" inputmode="numeric"', $html );
		self::assertStringContainsString( 'aria-label="' . \htmlspecialchars( 'Requests allowed per window — Rule 1', \ENT_QUOTES ) . '"', $html );
	}

	/**
	 * An empty policy says so instead of showing a lone blank row (P1).
	 *
	 * @return void
	 */
	public function test_an_empty_policy_says_the_defaults_apply(): void {
		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( 'No route rules yet', $html );
		self::assertStringContainsString( 'The list is empty.', $html );
	}

	/**
	 * A `+` pressed with nothing typed is a warning, not a change and not an error.
	 *
	 * @return void
	 */
	public function test_a_pressed_add_button_with_nothing_typed_changes_nothing(): void {
		$captured = array();

		Functions\when( 'add_settings_error' )->alias(
			static function ( string $setting, string $code, string $message, string $type = 'error' ) use ( &$captured ): void {
				unset( $setting );
				$captured[] = array( $code, $message, $type );
			}
		);

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'push' => array( 'ips' => '1' ),
					'add'  => array( 'ips' => '' ),
				),
			)
		);

		self::assertSame( array( array( 'antispam_early_add', 'Nothing to add: the field is empty.', 'warning' ) ), $captured );
		self::assertSame( array(), $this->stored()['ips'] ?? array(), 'nothing was added' );
	}

	/**
	 * A row with a path but no numbers names the row, keeps the typed path, and leaves the stored
	 * policy alone — and the refused input is shown exactly once (P2, P3, R7).
	 *
	 * @return void
	 */
	public function test_a_row_without_numbers_names_the_row_and_keeps_the_typed_path(): void {
		$captured = array();

		Functions\when( 'add_settings_error' )->alias(
			static function ( string $setting, string $code, string $message, string $type = 'error' ) use ( &$captured ): void {
				unset( $setting );
				$captured[] = array( $code, $message, $type );
			}
		);

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'routes' => array(
						0 => array(
							'path'   => '/checkout',
							'limit'  => '',
							'window' => '60',
						),
					),
				),
			)
		);

		self::assertSame( array( array( 'antispam_early_policy', 'Rule 1 needs a path, requests and seconds — or clear the whole row.', 'error' ) ), $captured );
		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString(), 'the stored policy is untouched' );

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( 'id="' . EarlySection::ERROR_ID . '"', $html, 'the error names the fields it is about' );
		self::assertStringContainsString( 'aria-invalid="true"', $html );
		self::assertStringContainsString( 'aria-describedby="' . EarlySection::ERROR_ID . '"', $html );
		self::assertStringContainsString( 'value="/checkout"', $html, 'what was typed is still in the field' );

		\ob_start();
		$this->section()->render();
		$again = (string) \ob_get_clean();

		self::assertStringNotContainsString( EarlySection::ERROR_ID, $again, 'the refused input is shown once' );
	}

	/**
	 * A paste that does not parse keeps the pasted text in the textarea for one screen (P3, R7).
	 *
	 * @return void
	 */
	public function test_a_refused_document_stays_in_the_textarea_until_shown_once(): void {
		$previous = '{"enabled":true,"ips":["192.0.2.1"]}';

		( new WpSettingsRepository() )->set( SettingKey::EarlyPolicy, \AntiSpam\Core\Domain\SettingValue::fromString( $previous ) );

		Functions\when( 'add_settings_error' )->justReturn( null );

		$this->section()->save( array( EarlySection::FIELD => '{"nonsense":true}' ) );

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( '{&quot;nonsense&quot;:true}', $html, 'the pasted document is still in the textarea, escaped' );
		self::assertStringContainsString( 'The advanced document has a field this version does not know. (early_policy.unknown_key)', $html );
		self::assertSame( $previous, ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );

		\ob_start();
		$this->section()->render();
		$again = (string) \ob_get_clean();

		self::assertStringNotContainsString( '{"nonsense":true}', $again );
		self::assertStringContainsString( '192.0.2.1', $again, 'the stored policy is shown again' );
	}

	/**
	 * An address the parser cannot read is refused with a sentence the owner understands, the stored
	 * policy is untouched, and the typed value stays in the form marked as invalid.
	 *
	 * @return void
	 */
	public function test_an_invalid_address_added_with_plus_is_refused_and_kept(): void {
		$captured = array();

		Functions\when( 'add_settings_error' )->alias(
			static function ( string $setting, string $code, string $message, string $type = 'error' ) use ( &$captured ): void {
				unset( $setting );
				$captured[] = array( $code, $message, $type );
			}
		);

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'push' => array( 'ips' => '1' ),
					'add'  => array( 'ips' => '203.0.113.999' ),
				),
			)
		);

		self::assertSame(
			array(
				array(
					'antispam_early_policy',
					'That policy was not applied: the previous one is still in force. An address must be an IP address or a CIDR block, for example 203.0.113.0/24. (early_policy.bad_address)',
					'error',
				),
			),
			$captured
		);
		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString(), 'the stored policy is untouched' );

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( '203.0.113.999', $html, 'the typed value is still there to be corrected' );
		self::assertStringContainsString( 'aria-invalid="true" aria-describedby="' . EarlySection::ERROR_ID . '"', $html );
		self::assertStringContainsString( 'id="' . EarlySection::ERROR_ID . '"', $html );
	}

	/**
	 * A bot marker that is not a lowercase token is refused the same way — nothing half-valid lands
	 * in the stored policy.
	 *
	 * @return void
	 */
	public function test_an_invalid_bot_marker_is_refused(): void {
		$captured = array();

		Functions\when( 'add_settings_error' )->alias(
			static function ( string $setting, string $code, string $message, string $type = 'error' ) use ( &$captured ): void {
				unset( $setting );
				$captured[] = array( $code, $message, $type );
			}
		);

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'push' => array( 'bots_deny' => '1' ),
					'add'  => array( 'bots_deny' => 'marker!' ),
				),
			)
		);

		self::assertSame( 'antispam_early_policy', $captured[0][0] ?? '' );
		self::assertStringContainsString( 'A bot marker is 2 to 32 lowercase letters, digits or hyphens. (early_policy.bad_bot_marker)', $captured[0][1] ?? '' );
		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );
	}

	/**
	 * A route path must start with `/` — the refusal names the reason and keeps the typed path.
	 *
	 * @return void
	 */
	public function test_a_route_path_without_a_leading_slash_is_refused(): void {
		$captured = array();

		Functions\when( 'add_settings_error' )->alias(
			static function ( string $setting, string $code, string $message, string $type = 'error' ) use ( &$captured ): void {
				unset( $setting );
				$captured[] = array( $code, $message, $type );
			}
		);

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'routes' => array(
						0 => array(
							'path'   => 'checkout',
							'limit'  => '5',
							'window' => '60',
						),
					),
				),
			)
		);

		self::assertStringContainsString( 'A route path must start with / and be at most 191 characters. (early_policy.bad_route_path)', $captured[0][1] ?? '' );
		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( 'value="checkout"', $html, 'the typed path is still in the field' );
	}

	/**
	 * The list cap is a refusal with a sentence, not a silent truncation or an unbounded document.
	 *
	 * @return void
	 */
	public function test_adding_past_the_address_limit_is_refused(): void {
		$captured = array();
		$full     = array();

		for ( $i = 0; $i < EarlyPolicy::MAX_ADDRESSES; $i++ ) {
			$full[] = '192.0.2.' . ( $i % 250 + 1 );
		}

		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( (string) \json_encode( array( 'ips' => $full ), \JSON_UNESCAPED_SLASHES ) )
		);

		Functions\when( 'add_settings_error' )->alias(
			static function ( string $setting, string $code, string $message, string $type = 'error' ) use ( &$captured ): void {
				unset( $setting );
				$captured[] = array( $code, $message, $type );
			}
		);

		$this->section()->save(
			array(
				EarlySection::FORM => array(
					'push' => array( 'ips' => '1' ),
					'add'  => array( 'ips' => '203.0.113.0/24' ),
				),
			)
		);

		self::assertStringContainsString( 'There are too many addresses. (early_policy.too_many_addresses)', $captured[0][1] ?? '' );
		self::assertCount( EarlyPolicy::MAX_ADDRESSES, $this->stored()['ips'] ?? array(), 'the stored list is unchanged' );
	}

	/**
	 * Resetting the policy clears it, and the card goes back to saying the defaults apply (P5).
	 *
	 * @return void
	 */
	public function test_a_reset_clears_the_policy(): void {
		$stored = '{"enabled":true,"routes":[{"path":"/checkout","limit":5,"window":60}],"ips":["192.0.2.1"]}';

		( new WpSettingsRepository() )->set( SettingKey::EarlyPolicy, \AntiSpam\Core\Domain\SettingValue::fromString( $stored ) );

		$this->section()->save(
			array(
				EarlySection::FIELD => $stored,
				EarlySection::FORM  => array( 'reset' => '1' ),
			)
		);

		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( 'No route rules yet', $html, 'the empty state replaces the rows' );
		self::assertStringNotContainsString( 'las-danger', $html, 'nothing left to reset, so no control for it' );
	}

	/**
	 * The reset is read before the document: an untouched textarea still carries the fingerprint of
	 * the policy the owner just cleared, and answering it would write the policy straight back
	 * (ADR-262 keeps that textarea honest for every other submit).
	 *
	 * @return void
	 */
	public function test_a_reset_outranks_an_untouched_document(): void {
		$stored = '{"enabled":true,"ips":["192.0.2.1"]}';

		( new WpSettingsRepository() )->set( SettingKey::EarlyPolicy, \AntiSpam\Core\Domain\SettingValue::fromString( $stored ) );

		$this->section()->save(
			array(
				EarlySection::FIELD => $stored,
				EarlySection::FORM  => array(
					'reset'    => '1',
					'rendered' => \hash( 'sha256', $stored ),
				),
			)
		);

		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );
	}

	/**
	 * The reset is a two-step control: the disclosure names what disappears, and the button posts
	 * inside the same option — no script, no new route (P5, R13–R16).
	 *
	 * @return void
	 */
	public function test_the_reset_control_names_what_it_removes(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString(
				'{"routes":[{"path":"/checkout","limit":5,"window":60},{"path":"/login","limit":3,"window":60}],"ips":["192.0.2.1"],"allowIps":["198.51.100.7"],"bots":{"deny":["bytespider"]}}'
			)
		);

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( '<details class="las-details las-danger">', $html );
		self::assertStringContainsString( 'Reset to the plugin defaults…', $html );
		self::assertStringContainsString( 'Removes route rules: 2, addresses: 2, bot markers: 1.', $html );
		self::assertStringContainsString( 'name="' . self::field( EarlySection::FORM, 'reset' ) . '" value="1"', $html );
		self::assertStringContainsString( 'class="button las-danger__button"', $html, 'the button is the one the skin paints (AdminAssetsTest)' );
		self::assertStringContainsString( 'Yes, reset', $html );
		self::assertStringContainsString( 'formnovalidate', $html );
	}

	/**
	 * A fresh install is already on the defaults, so there is nothing to reset and no dead control.
	 *
	 * @return void
	 */
	public function test_an_empty_policy_offers_no_reset(): void {
		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringNotContainsString( 'las-danger', $html );
		self::assertStringNotContainsString( 'Reset to the plugin defaults', $html );
	}

	/**
	 * The reset needs the same two keys as the rest of the card: `manage_options` and the plan.
	 *
	 * @return void
	 */
	public function test_a_reset_without_the_capability_or_the_plan_does_nothing(): void {
		$stored = '{"enabled":true,"ips":["192.0.2.1"]}';
		$free   = new EarlySection(
			new WpSettingsRepository(),
			new WpTranslator(),
			Entitlement::of( Plan::Free, LicenseStatus::Active, 1 )
		);

		( new WpSettingsRepository() )->set( SettingKey::EarlyPolicy, \AntiSpam\Core\Domain\SettingValue::fromString( $stored ) );

		$free->save( array( EarlySection::FORM => array( 'reset' => '1' ) ) );

		self::assertSame( $stored, ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );

		Functions\when( 'current_user_can' )->justReturn( false );

		$this->section()->save( array( EarlySection::FORM => array( 'reset' => '1' ) ) );

		self::assertSame( $stored, ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );
	}

	/**
	 * The reset is confirmed once: the note travels in a transient because `options.php` redirects,
	 * and it is read once so the second screen is the plain empty card (P5, R14).
	 *
	 * @return void
	 */
	public function test_the_reset_note_shows_once(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( '{"enabled":true,"ips":["192.0.2.1"]}' )
		);

		$this->section()->save(
			array(
				EarlySection::FIELD => '{"enabled":true,"ips":["192.0.2.1"]}',
				EarlySection::FORM  => array( 'reset' => '1' ),
			)
		);

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringContainsString( 'Reset: the plugin defaults are in effect now.', $html );
		self::assertStringContainsString( 'role="status"', $html );

		\ob_start();
		$this->section()->render();
		$again = (string) \ob_get_clean();

		self::assertStringNotContainsString( 'the plugin defaults are in effect now', $again );
	}

	/**
	 * A refused submission keeps a draft in a transient; a reset clears the policy and the draft with
	 * it, so the error and the typed document do not outlive the decision (P5, P3).
	 *
	 * @return void
	 */
	public function test_a_reset_drops_the_refused_draft_too(): void {
		( new WpSettingsRepository() )->set(
			SettingKey::EarlyPolicy,
			\AntiSpam\Core\Domain\SettingValue::fromString( '{"enabled":true,"ips":["192.0.2.1"]}' )
		);

		Functions\when( 'add_settings_error' )->justReturn( null );

		$this->section()->save( array( EarlySection::FIELD => '{"nonsense":true}' ) );

		$this->section()->save( array( EarlySection::FORM => array( 'reset' => '1' ) ) );

		\ob_start();
		$this->section()->render();
		$html = (string) \ob_get_clean();

		self::assertStringNotContainsString( 'nonsense', $html, 'the refused document is gone with the policy' );
		self::assertStringNotContainsString( 'las-row__error', $html, 'no error is shown for a policy that no longer exists' );
		self::assertSame( '', ( new WpSettingsRepository() )->get( SettingKey::EarlyPolicy )->asString() );
	}

	/**
	 * The counts are read from the stored document, defensively: a policy with nothing to remove, and
	 * a stored value that does not parse, both show zeroes and can still be reset (P5).
	 *
	 * @return void
	 */
	public function test_the_counts_fall_back_to_zeroes(): void {
		foreach ( array( '{"enabled":true}', 'not json at all' ) as $stored ) {
			( new WpSettingsRepository() )->set( SettingKey::EarlyPolicy, \AntiSpam\Core\Domain\SettingValue::fromString( $stored ) );

			\ob_start();
			$this->section()->render();
			$html = (string) \ob_get_clean();

			self::assertStringContainsString( 'Removes route rules: 0, addresses: 0, bot markers: 0.', $html, $stored );
			self::assertStringContainsString( 'name="' . self::field( EarlySection::FORM, 'reset' ) . '" value="1"', $html, $stored );
		}
	}
}
