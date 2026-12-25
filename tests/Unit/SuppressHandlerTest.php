<?php
/**
 * ADR-076 — "never touch this client": capability, nonce, plan, then one row in the allow list.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Pro\SuppressHandler;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemorySuppressionStore;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * The allow list is the one place where a mis-click changes protection, so every gate is asserted.
 */
final class SuppressHandlerTest extends WordPressTestCase {

	/**
	 * A salted subject hash, as the log stores it.
	 *
	 * @var string
	 */
	private const HASH = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

	/**
	 * Removes the posted fields.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $_POST['hash'], $_POST['kind'] );

		parent::tearDown();
	}

	/**
	 * Without the capability the request stops before the nonce or the store.
	 *
	 * @return void
	 */
	public function test_a_user_without_the_capability_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'check_admin_referer' )->never();
		Functions\expect( 'wp_die' )->once()->andThrow( new RuntimeException( 'forbidden' ) );

		$this->expectException( RuntimeException::class );

		$store = new InMemorySuppressionStore( new FrozenClock() );
		$this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ), $store )->handle();

		self::assertSame( 0, $store->count() );
	}

	/**
	 * The capability alone is not authorisation: a missing nonce stops the write.
	 *
	 * @return void
	 */
	public function test_a_missing_nonce_is_refused(): void {
		$store = new InMemorySuppressionStore( new FrozenClock() );

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->andThrow( new RuntimeException( 'nonce' ) );

		$this->expectException( RuntimeException::class );

		$this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ), $store )->handle();

		self::assertSame( 0, $store->count() );
	}

	/**
	 * A Free site keeps the log screen (Free) but not the one-click allow list (paid).
	 *
	 * @return void
	 */
	public function test_a_free_plan_is_refused_with_a_reason(): void {
		$store = new InMemorySuppressionStore( new FrozenClock() );

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );

		$message = '';

		Functions\expect( 'wp_die' )->once()->andReturnUsing(
			static function ( $text ) use ( &$message ): void {
				$message = (string) $text;

				throw new RuntimeException( 'locked' );
			}
		);

		try {
			$this->handler( Entitlement::free(), $store )->handle();
			self::fail( 'a Free plan must not write to the allow list' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'locked', $exception->getMessage() );
		}

		self::assertStringContainsString( 'suppression workflow', $message );
		self::assertSame( 0, $store->count() );
	}

	/**
	 * A paying site gets the suppression, and the request is redirected instead of running on.
	 *
	 * @return void
	 */
	public function test_a_paid_plan_writes_the_suppression(): void {
		$store = new InMemorySuppressionStore( new FrozenClock() );

		$_POST['hash'] = self::HASH;
		$_POST['kind'] = 'ip';

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'sanitize_text_field' )->returnArg();
		Functions\when( 'sanitize_key' )->returnArg();
		Functions\when( 'wp_unslash' )->returnArg();
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/options-general.php?page=antispam-log' );
		Functions\when( 'add_query_arg' )->justReturn( 'https://example.test/wp-admin/options-general.php?page=antispam-log&antispam-suppressed=1' );
		// Returning false is how the handler learns it must not `exit` (see handle()).
		Functions\when( 'wp_safe_redirect' )->justReturn( false );

		$this->handler( Entitlement::of( Plan::Studio, LicenseStatus::Active ), $store )->handle();

		self::assertSame( 1, $store->count() );
		self::assertTrue(
			$store->isSuppressed( Subject::fromHash( self::HASH ), $this->context() ),
			'the hash from the log row must land in the allow list'
		);
	}

	/**
	 * Handler wired the way the bootstrap wires it.
	 *
	 * @param Entitlement              $entitlement Current entitlement.
	 * @param InMemorySuppressionStore $store Allow list under test.
	 * @return SuppressHandler
	 */
	private function handler( Entitlement $entitlement, InMemorySuppressionStore $store ): SuppressHandler {
		return new SuppressHandler( $store, new WpTranslator(), $entitlement, new FrozenClock() );
	}

	/**
	 * Context for the assertion above.
	 *
	 * @return \AntiSpam\Core\Domain\Context
	 */
	private function context(): \AntiSpam\Core\Domain\Context {
		return new \AntiSpam\Core\Domain\Context( 'test', true, 'uk', 'test', new FrozenClock() );
	}
}
