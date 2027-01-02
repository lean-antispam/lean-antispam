<?php
/**
 * ADR-078 — the list handlers: capability, nonce, plan. The writes belong to the integration suite.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Pro\WpCustomListStore;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Pro\ListActionHandler;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * Every action shares the same three gates, so they are asserted once per action.
 */
final class ListActionHandlerTest extends WordPressTestCase {

	/**
	 * No capability, no write.
	 *
	 * @return void
	 */
	public function test_a_user_without_the_capability_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'check_admin_referer' )->never();
		Functions\expect( 'wp_die' )->once()->andThrow( new RuntimeException( 'forbidden' ) );

		$this->expectException( RuntimeException::class );

		$this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ) )->add();
	}

	/**
	 * A missing nonce stops the write even for an administrator.
	 *
	 * @return void
	 */
	public function test_a_missing_nonce_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->andThrow( new RuntimeException( 'nonce' ) );

		$this->expectException( RuntimeException::class );

		$this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ) )->remove();
	}

	/**
	 * The lists are a paid row, and an import on Free changes nothing.
	 *
	 * @return void
	 */
	public function test_a_free_plan_is_refused_with_a_reason(): void {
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
			$this->handler( Entitlement::free() )->import();
			self::fail( 'a Free plan must not import into the lists' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'locked', $exception->getMessage() );
		}

		self::assertStringContainsString( 'paid plans', $message );
	}

	/**
	 * Handler over the real store (no database in a unit test, which is fine: the refusals never ask).
	 *
	 * @param Entitlement $entitlement Current entitlement.
	 * @return ListActionHandler
	 */
	private function handler( Entitlement $entitlement ): ListActionHandler {
		return new ListActionHandler( new WpCustomListStore( new FrozenClock() ), new WpTranslator(), $entitlement );
	}
}
