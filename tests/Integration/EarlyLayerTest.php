<?php
/**
 * The early layer on a real WordPress: the owner's policy really refuses a request (ADR-105/108).
 *
 * The unit suite proves `EarlyLayer::assess()` against a fake settings store. What only a real site
 * can show is that the policy the settings screen stores is the one the guard reads, that the
 * counters live in the real rate-limit option, and that without a licensed plan the policy is
 * silently ignored — the free protection stays exactly the same (ADR-062).
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\PlanMatrix;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Engine\EarlyFlood;
use AntiSpam\Core\Engine\EarlyLayer;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\Hook\EarlyRequestGuard;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use AntiSpam\Tests\Support\RecordingEventDispatcher;

/**
 * The guard, the real settings option and the real counters behind it.
 */
final class EarlyLayerTest extends WordPressTestCase {

	/**
	 * Server variables this test replaces.
	 *
	 * @var array<string,string|null>
	 */
	private array $server = array();

	/**
	 * Schema in place and a clean request environment.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();

		foreach ( array( 'REMOTE_ADDR', 'REQUEST_METHOD', 'REQUEST_URI', 'HTTP_USER_AGENT' ) as $name ) {
			$this->server[ $name ] = isset( $_SERVER[ $name ] ) ? (string) $_SERVER[ $name ] : null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- restoring the test's own server state.
		}
	}

	/**
	 * Leaves the server superglobal as it was found.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( $this->server as $name => $value ) {
			if ( null === $value ) {
				unset( $_SERVER[ $name ] );
			} else {
				$_SERVER[ $name ] = $value; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized, WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- test fixture.
			}
		}

		parent::tear_down();
	}

	/**
	 * An address the policy names is refused with 403, and the reason is the owner's rule.
	 *
	 * @return void
	 */
	public function test_an_address_the_policy_refuses_is_denied(): void {
		$this->policy( '{"ips":["203.0.113.0/24"]}' );
		$this->request( '203.0.113.5', 'POST', '/checkout' );

		$verdict = $this->guard( $this->agency() )->handle();

		self::assertNotNull( $verdict, 'the policy did not refuse the address it names' );
		self::assertTrue( $verdict->isDenied() );
		self::assertTrue( $verdict->isEnforced(), 'the owner rule was treated as log-only' );
		self::assertSame( Reason::EarlyOwnerRule, $verdict->reason() );
		self::assertSame( 403, $verdict->httpStatus() );
	}

	/**
	 * An address outside the policy walks through untouched.
	 *
	 * @return void
	 */
	public function test_an_address_outside_the_policy_is_not_denied(): void {
		$this->policy( '{"ips":["203.0.113.0/24"]}' );
		$this->request( '198.51.100.20', 'POST', '/checkout' );

		self::assertNull( $this->guard( $this->agency() )->handle(), 'the policy refused an address it does not name' );
	}

	/**
	 * An allow-listed address is exempt from the owner's rules and from the counters.
	 *
	 * @return void
	 */
	public function test_an_allow_listed_address_passes(): void {
		$this->policy( '{"allowIps":["203.0.113.7"]}' );
		$this->request( '203.0.113.7', 'POST', '/checkout' );

		self::assertNull( $this->guard( $this->agency() )->handle(), 'an explicitly trusted address was refused' );
	}

	/**
	 * The same policy on a Free plan is ignored: unpaid tuning changes nothing (ADR-062).
	 *
	 * @return void
	 */
	public function test_a_free_plan_ignores_the_policy(): void {
		$this->policy( '{"ips":["203.0.113.0/24"]}' );
		$this->request( '203.0.113.5', 'POST', '/checkout' );

		self::assertNull(
			$this->guard( Entitlement::of( Plan::Free, LicenseStatus::Missing ) )->handle(),
			'a Free site enforced a paid policy'
		);
	}

	/**
	 * The route window is counted by the real limiter: the third POST is over a limit of two.
	 *
	 * @return void
	 */
	public function test_the_route_window_refuses_the_request_after_the_limit(): void {
		$this->policy( '{"routes":[{"path":"/checkout","limit":2,"window":60}]}' );
		$this->request( '198.51.100.7', 'POST', '/checkout' );

		$guard = $this->guard( $this->agency() );

		self::assertNull( $guard->handle(), 'the first request was already over the limit' );
		self::assertNull( $guard->handle(), 'the second request was already over the limit' );

		$verdict = $guard->handle();

		self::assertNotNull( $verdict, 'the third request was not counted' );
		self::assertSame( Reason::EarlyFlood, $verdict->reason() );
		self::assertSame( 429, $verdict->httpStatus() );
		self::assertTrue( $verdict->isEnforced() );
	}

	/**
	 * Stores the policy JSON the settings screen would store.
	 *
	 * @param string $json Document.
	 * @return void
	 */
	private function policy( string $json ): void {
		$values = new WpSettingsRepository();
		$values->set( SettingKey::EarlyPolicy, SettingValue::fromString( $json ) );
		$values->set( SettingKey::EarlyFloodMode, SettingValue::fromString( 'deny' ) );
	}

	/**
	 * The request the reader will see.
	 *
	 * @param string $address Client address.
	 * @param string $method HTTP method.
	 * @param string $uri Path.
	 * @return void
	 */
	private function request( string $address, string $method, string $uri ): void {
		$_SERVER['REMOTE_ADDR']     = $address; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- test fixture.
		$_SERVER['REQUEST_METHOD']  = $method; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- test fixture.
		$_SERVER['REQUEST_URI']     = $uri; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- test fixture.
		$_SERVER['HTTP_USER_AGENT'] = 'curl/8.5.0'; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- test fixture.
	}

	/**
	 * The guard the site boots, on the entitlement under test.
	 *
	 * @param Entitlement $entitlement Plan in force.
	 * @return EarlyRequestGuard
	 */
	private function guard( Entitlement $entitlement ): EarlyRequestGuard {
		$values = new WpSettingsRepository();
		$clock  = new SystemClock();

		return new EarlyRequestGuard(
			new EarlyLayer( new ArrayDatasetProvider(), $values ),
			new RecordingEventDispatcher(),
			new EarlyFlood( new WpRateLimiter( $clock ), $values ),
			new WpRequestReader(),
			static fn (): EarlyPolicy => EarlyPolicy::forSite( $values, new PlanMatrix(), $entitlement )
		);
	}

	/**
	 * The plan that sells the early layer.
	 *
	 * @return Entitlement
	 */
	private function agency(): Entitlement {
		return Entitlement::of( Plan::Agency, LicenseStatus::Active, 1 );
	}
}
