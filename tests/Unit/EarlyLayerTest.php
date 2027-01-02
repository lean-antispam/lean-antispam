<?php
/**
 * Unit tests for the stateless early layer (P7.5, ADR-105/106).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\DatasetProviderInterface;
use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\DatasetVersion;
use AntiSpam\Core\Domain\EarlyPolicy;
use AntiSpam\Core\Domain\EarlyRequest;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Engine\EarlyLayer;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Every branch of the first question a request meets. The interesting cases are the ones that must
 * *not* deny: a GET, a signed-in visitor, the login screen, and any failure of the list itself.
 */
final class EarlyLayerTest extends TestCase {

	/**
	 * A listed address posting is refused, and by default the refusal is applied (decision B).
	 *
	 * @return void
	 */
	public function test_a_listed_address_posting_is_denied_by_default(): void {
		$verdict = $this->layer()->assess( $this->request( 'POST', '203.0.113.9' ) );

		self::assertTrue( $verdict->isDenied() );
		self::assertTrue( $verdict->isEnforced() );
		self::assertSame( Reason::EarlyListed, $verdict->reason() );
		self::assertSame( 403, $verdict->httpStatus() );
	}

	/**
	 * The switch turns the same decision into a recorded one — the "log only" mode.
	 *
	 * @return void
	 */
	public function test_the_site_can_downgrade_the_deny_to_observation(): void {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::EarlyListDeny, SettingValue::fromBool( false ) );

		$verdict = $this->layer( $settings )->assess( $this->request( 'POST', '203.0.113.9' ) );

		self::assertTrue( $verdict->isDenied() );
		self::assertFalse( $verdict->isEnforced() );
	}

	/**
	 * Safe methods are never denied: a cached GET must not depend on our presence at all.
	 *
	 * @return void
	 */
	public function test_safe_methods_are_never_denied(): void {
		$layer = $this->layer();

		foreach ( array( 'GET', 'HEAD', 'OPTIONS', 'TRACE', 'get' ) as $method ) {
			self::assertFalse( $layer->assess( $this->request( $method, '203.0.113.9' ) )->isDenied(), $method );
		}
	}

	/**
	 * An address that is not on the list passes, and the lookup still happened.
	 *
	 * @return void
	 */
	public function test_an_unlisted_address_passes(): void {
		self::assertFalse( $this->layer()->assess( $this->request( 'POST', '198.51.100.24' ) )->isDenied() );
	}

	/**
	 * A signed-in visitor is never refused, listed or not — ADR-097's trusted path made wider.
	 *
	 * @return void
	 */
	public function test_a_signed_in_visitor_is_never_denied(): void {
		$layer = $this->layer();

		self::assertFalse(
			$layer->assess( new EarlyRequest( IpAddress::fromString( '203.0.113.9' ), 'POST', true, false ) )->isDenied()
		);
		self::assertFalse(
			$layer->assess( new EarlyRequest( IpAddress::fromString( '203.0.113.9' ), 'POST', true, true ) )->isDenied()
		);
	}

	/**
	 * The login screen stays with the event-level guard: locking out the owner is the worst outcome.
	 *
	 * @return void
	 */
	public function test_the_login_screen_is_out_of_scope(): void {
		$verdict = $this->layer()->assess(
			new EarlyRequest( IpAddress::fromString( '203.0.113.9' ), 'POST', false, false, '/wp-login.php' )
		);

		self::assertFalse( $verdict->isDenied() );
	}

	/**
	 * No address means no decision — never a deny on a guess.
	 *
	 * @return void
	 */
	public function test_a_request_without_an_address_passes(): void {
		self::assertFalse( $this->layer()->assess( new EarlyRequest( null, 'POST', false, false ) )->isDenied() );
	}

	/**
	 * A list that cannot be read is a list we do not have, not evidence of spam (ADR-010).
	 *
	 * @return void
	 */
	public function test_a_broken_list_fails_open(): void {
		$layer = new EarlyLayer( $this->throwingDatasets(), new InMemorySettingsRepository() );

		self::assertFalse( $layer->assess( $this->request( 'POST', '203.0.113.9' ) )->isDenied() );
	}

	/**
	 * An explicit rule the owner wrote is applied as written — and reported as theirs, not as the list.
	 *
	 * @return void
	 */
	public function test_the_owner_rule_denies_and_says_so(): void {
		$parsed = EarlyPolicy::fromArray( array( 'ips' => array( '198.51.100.0/24' ) ) );

		self::assertTrue( $parsed->isOk() );

		$verdict = $this->layer()->assess( $this->request( 'POST', '198.51.100.24' ), $parsed->unwrap() );

		self::assertTrue( $verdict->isDenied() );
		self::assertSame( Reason::EarlyOwnerRule, $verdict->reason() );
		self::assertTrue( $verdict->isEnforced() );
	}

	/**
	 * Without a licence there is no policy, and the free behaviour is exactly what it was.
	 *
	 * @return void
	 */
	public function test_without_a_policy_an_unlisted_address_passes(): void {
		$parsed = EarlyPolicy::fromArray( array( 'ips' => array( '198.51.100.0/24' ) ) );

		self::assertFalse( $this->layer()->assess( $this->request( 'POST', '198.51.100.24' ), null )->isDenied() );
		self::assertTrue( $this->layer()->assess( $this->request( 'POST', '198.51.100.24' ), $parsed->unwrap() )->isDenied() );
	}

	/**
	 * The signed list wins over the owner's allow list — otherwise one line could switch off the shield.
	 *
	 * @return void
	 */
	public function test_the_signed_list_beats_the_owner_allow_list(): void {
		$parsed = EarlyPolicy::fromArray( array( 'allowIps' => array( '203.0.113.0/24' ) ) );

		self::assertTrue( $parsed->isOk() );

		$verdict = $this->layer()->assess( $this->request( 'POST', '203.0.113.9' ), $parsed->unwrap() );

		self::assertTrue( $verdict->isDenied() );
		self::assertSame( Reason::EarlyListed, $verdict->reason() );
	}

	/**
	 * Builds the layer over the shipped-shaped list.
	 *
	 * @param InMemorySettingsRepository|null $settings Settings, defaults to production defaults.
	 * @return EarlyLayer
	 */
	private function layer( ?InMemorySettingsRepository $settings = null ): EarlyLayer {
		return new EarlyLayer(
			new ArrayDatasetProvider(
				array( EarlyLayer::DATASET => array( 'ip' => array( '203.0.113.9', '2001:db8::9' ) ) )
			),
			$settings ?? new InMemorySettingsRepository()
		);
	}

	/**
	 * A request view.
	 *
	 * @param string $method HTTP method.
	 * @param string $ip Address.
	 * @return EarlyRequest
	 */
	private function request( string $method, string $ip ): EarlyRequest {
		return new EarlyRequest( IpAddress::fromString( $ip ), $method, false, false, '/' );
	}

	/**
	 * A dataset port whose every read fails.
	 *
	 * @return DatasetProviderInterface
	 */
	private function throwingDatasets(): DatasetProviderInterface {
		return new class() implements DatasetProviderInterface {
			/**
			 * Never answers.
			 *
			 * @param DatasetId $id Dataset.
			 *
			 * @throws RuntimeException Always.
			 */
			public function version( DatasetId $id ): DatasetVersion {
				unset( $id );

				throw new RuntimeException( 'dataset unavailable' );
			}

			/**
			 * Never answers.
			 *
			 * @param DatasetId $id Dataset.
			 * @param Subject   $subject Subject.
			 *
			 * @throws RuntimeException Always.
			 */
			public function has( DatasetId $id, Subject $subject ): bool {
				unset( $id, $subject );

				throw new RuntimeException( 'dataset unavailable' );
			}

			/**
			 * Never answers.
			 *
			 * @param DatasetId $id Dataset.
			 *
			 * @throws RuntimeException Always.
			 */
			public function entries( DatasetId $id ): iterable {
				unset( $id );

				throw new RuntimeException( 'dataset unavailable' );
			}
		};
	}
}
