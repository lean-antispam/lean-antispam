<?php
/**
 * Unit tests for the owner's early-layer policy (P7.5 C1, ADR-108).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\Feature;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Pro\PlanTable;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;

/**
 * The policy is data with a validator: what it accepts, what it refuses, and what "no policy" means.
 */
final class EarlyPolicyTest extends TestCase {

	/**
	 * Skips this suite when the add-on is not in the tree (ADR-116).
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		\AntiSpam\Tests\Support\AddonPresence::skipIfMissing( $this );
	}

	/**
	 * A full document is understood field by field.
	 *
	 * @return void
	 */
	public function test_a_full_policy_is_read(): void {
		$policy = $this->parse(
			array(
				'enabled'  => true,
				'hardMode' => true,
				'routes'   => array(
					array(
						'path'   => '/checkout',
						'limit'  => 5,
						'window' => 60,
					),
				),
				'ips'      => array( '203.0.113.0/24', '2001:db8::/32', '198.51.100.7' ),
				'allowIps' => array( '192.0.2.0/24' ),
				'bots'     => array(
					'deny'  => array( 'bytespider' ),
					'allow' => array( 'gptbot' ),
				),
			)
		);

		self::assertTrue( $policy->isEnabled() );
		self::assertTrue( $policy->isHardMode() );
		self::assertSame(
			array(
				'limit'  => 5,
				'window' => 60,
			),
			$policy->routeFor( '/checkout' )
		);
		self::assertSame(
			array(
				'limit'  => 5,
				'window' => 60,
			),
			$policy->routeFor( '/checkout?step=2' )
		);
		self::assertNull( $policy->routeFor( '/other' ) );

		self::assertTrue( $policy->deniesAddress( IpAddress::fromString( '203.0.113.42' ) ) );
		self::assertTrue( $policy->deniesAddress( IpAddress::fromString( '2001:db8::7' ) ) );
		self::assertTrue( $policy->deniesAddress( IpAddress::fromString( '198.51.100.7' ) ) );
		self::assertFalse( $policy->deniesAddress( IpAddress::fromString( '198.51.100.8' ) ) );

		self::assertTrue( $policy->allowsAddress( IpAddress::fromString( '192.0.2.9' ) ) );
		self::assertFalse( $policy->allowsAddress( IpAddress::fromString( '203.0.113.42' ) ) );
	}

	/**
	 * Wildcards are prefixes, and nothing else is a pattern.
	 *
	 * @return void
	 */
	public function test_route_matching_is_prefix_or_exact(): void {
		$policy = $this->parse(
			array(
				'routes' => array(
					array(
						'path'   => '/wp-comments-post.php',
						'limit'  => 3,
						'window' => 30,
					),
				),
			)
		);

		$rule = $policy->routeFor( '/wp-comments-post.php' );

		self::assertNotNull( $rule );
		self::assertSame( 3, $rule['limit'] );
		self::assertNull( $policy->routeFor( '/wp-comments-post.php/x' ) );

		$wildcard = $this->parse(
			array(
				'routes' => array(
					array(
						'path'   => '/checkout/*',
						'limit'  => 4,
						'window' => 30,
					),
				),
			)
		);

		$wild = $wildcard->routeFor( '/checkout/pay' );

		self::assertNotNull( $wild );
		self::assertSame( 4, $wild['limit'] );
		self::assertNull( $wildcard->routeFor( '/other' ) );
	}

	/**
	 * Bot markers are matched on the declared agent, case-insensitively.
	 *
	 * @return void
	 */
	public function test_bot_lists_match_declared_agents(): void {
		$policy = $this->parse(
			array(
				'bots' => array(
					'deny'  => array( 'bytespider' ),
					'allow' => array( 'gptbot' ),
				),
			)
		);

		$spider = UserAgent::fromString( 'Mozilla/5.0 (compatible; Bytespider; spider-feedback@bytedance.com)' );
		$gpt    = UserAgent::fromString( 'Mozilla/5.0 (compatible; GPTBot/1.2; +https://openai.com/gptbot)' );
		$human  = UserAgent::fromString( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0' );

		self::assertSame( 'bytespider', $policy->deniesBot( $spider ) );
		self::assertNull( $policy->deniesBot( $gpt ) );
		self::assertSame( 'gptbot', $policy->allowsBot( $gpt ) );
		self::assertNull( $policy->allowsBot( $human ) );
	}

	/**
	 * Deny by default: an unknown field is refused, not skipped.
	 *
	 * @return void
	 */
	public function test_an_unknown_field_is_refused(): void {
		$result = EarlyPolicy::fromArray(
			array(
				'routes'    => array(),
				'smartMode' => true,
			)
		);

		self::assertTrue( $result->isErr() );
		self::assertSame( 'early_policy.unknown_key', $result->failure()?->code() );
	}

	/**
	 * The limits are limits: values outside them are refused.
	 *
	 * @return void
	 */
	public function test_out_of_range_values_are_refused(): void {
		$cases = array(
			array(
				'routes' => array(
					array(
						'path'   => 'checkout',
						'limit'  => 5,
						'window' => 60,
					),
				),
			),
			array(
				'routes' => array(
					array(
						'path'   => '/checkout',
						'limit'  => 0,
						'window' => 60,
					),
				),
			),
			array(
				'routes' => array(
					array(
						'path'   => '/checkout',
						'limit'  => 5,
						'window' => 0,
					),
				),
			),
			array(
				'routes' => array(
					array(
						'path'  => '/checkout',
						'limit' => 5,
					),
				),
			),
			array( 'ips' => array( '203.0.113.0/33' ) ),
			array( 'ips' => array( 'not-an-address' ) ),
			array( 'ips' => '203.0.113.0/24' ),
			array( 'bots' => array( 'deny' => array( 'B A D' ) ) ),
			array( 'bots' => 'gptbot' ),
		);

		foreach ( $cases as $case ) {
			self::assertTrue( EarlyPolicy::fromArray( $case )->isErr(), (string) \json_encode( $case ) );
		}
	}

	/**
	 * The policy cannot be inflated into a pattern bomb.
	 *
	 * @return void
	 */
	public function test_the_lists_are_bounded(): void {
		$routes = array();

		for ( $i = 0; $i <= EarlyPolicy::MAX_ROUTES; $i++ ) {
			$routes[] = array(
				'path'   => '/route' . $i,
				'limit'  => 1,
				'window' => 60,
			);
		}

		self::assertTrue( EarlyPolicy::fromArray( array( 'routes' => $routes ) )->isErr() );

		$blocks = array();

		for ( $i = 0; $i <= EarlyPolicy::MAX_ADDRESSES; $i++ ) {
			$blocks[] = '203.0.113.' . ( $i % 254 );
		}

		self::assertTrue( EarlyPolicy::fromArray( array( 'ips' => $blocks ) )->isErr() );
		self::assertTrue( EarlyPolicy::fromArray( array( 'ips' => array( \str_repeat( 'a', EarlyPolicy::MAX_PATH + 1 ) ) ) )->isErr() );
	}

	/**
	 * Invalid JSON is a refusal with a code, never an exception.
	 *
	 * @return void
	 */
	public function test_invalid_json_is_refused(): void {
		$result = EarlyPolicy::parse( '{"enabled":' );

		self::assertTrue( $result->isErr() );
		self::assertSame( 'early_policy.invalid_json', $result->failure()?->code() );
	}

	/**
	 * No licence means no policy: the JSON is never read, and the free defaults stand (ADR-062).
	 *
	 * @return void
	 */
	public function test_a_free_plan_has_no_policy(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::EarlyPolicy, SettingValue::fromString( '{"hardMode":true}' ) );

		$free = EarlyPolicy::forSite(
			$settings,
			new PlanMatrix( PlanTable::rows() ),
			Entitlement::of( Plan::Free, LicenseStatus::Active )
		);

		self::assertFalse( $free->isEnabled() );
		self::assertFalse( $free->isHardMode() );

		$studio = EarlyPolicy::forSite(
			$settings,
			new PlanMatrix( PlanTable::rows() ),
			Entitlement::of( Plan::Studio, LicenseStatus::Active )
		);

		self::assertTrue( $studio->isEnabled() );
		self::assertTrue( $studio->isHardMode() );
	}

	/**
	 * An empty setting and a broken document both mean "no policy", silently and safely.
	 *
	 * @return void
	 */
	public function test_empty_or_broken_policies_fall_back_to_defaults(): void {
		$matrix      = new PlanMatrix( PlanTable::rows() );
		$entitlement = Entitlement::of( Plan::Agency, LicenseStatus::Active );

		$empty = new InMemorySettingsRepository();
		self::assertFalse( EarlyPolicy::forSite( $empty, $matrix, $entitlement )->isEnabled() );

		$broken = new InMemorySettingsRepository();
		$broken->set( SettingKey::EarlyPolicy, SettingValue::fromString( '{"nope":1}' ) );
		self::assertFalse( EarlyPolicy::forSite( $broken, $matrix, $entitlement )->isEnabled() );
	}

	/**
	 * Round-trip: what the screen writes back is what the validator accepts.
	 *
	 * @return void
	 */
	public function test_the_document_round_trips(): void {
		$policy = $this->parse(
			array(
				'routes'   => array(
					array(
						'path'   => '/checkout',
						'limit'  => 5,
						'window' => 60,
					),
				),
				'ips'      => array( '203.0.113.0/24', '2001:db8::1' ),
				'allowIps' => array( '192.0.2.1' ),
				'bots'     => array( 'deny' => array( 'bytespider' ) ),
			)
		);

		$again = EarlyPolicy::fromArray( $policy->toArray() );

		self::assertTrue( $again->isOk() );
		self::assertSame( $policy->toArray(), $again->unwrap()->toArray() );
	}

	/**
	 * The feature is sold by Studio and Agency, and by nobody else.
	 *
	 * @return void
	 */
	public function test_the_feature_is_a_paid_row(): void {
		$matrix = new PlanMatrix( PlanTable::rows() );

		self::assertFalse( $matrix->allows( Entitlement::of( Plan::Free, LicenseStatus::Active ), Feature::EarlyTuning ) );
		self::assertFalse( $matrix->allows( Entitlement::of( Plan::Solo, LicenseStatus::Active ), Feature::EarlyTuning ) );
		self::assertTrue( $matrix->allows( Entitlement::of( Plan::Studio, LicenseStatus::Active ), Feature::EarlyTuning ) );
		self::assertTrue( $matrix->allows( Entitlement::of( Plan::Agency, LicenseStatus::Active ), Feature::EarlyTuning ) );
	}

	/**
	 * Parses a document, failing the test when it is refused.
	 *
	 * @param array<string,mixed> $data Document.
	 * @return EarlyPolicy
	 */
	private function parse( array $data ): EarlyPolicy {
		$result = EarlyPolicy::fromArray( $data );

		self::assertTrue( $result->isOk(), 'policy refused: ' . ( $result->failure()?->code() ?? '' ) );

		return $result->unwrap();
	}
}
