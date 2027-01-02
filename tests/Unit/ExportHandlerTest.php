<?php
/**
 * ADR-075 — the CSV export: capability, then nonce, then the paid row, and only then the database.
 *
 * A download is the one place where "the user clicked a link" is not authorisation, so the order is
 * the test: nothing may be read before all three checks pass.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Pro\ExportHandler;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * Denials are `wp_die`, not exceptions of our own: that is what WordPress shows and what admins expect.
 */
final class ExportHandlerTest extends WordPressTestCase {

	/**
	 * A visitor without `manage_options` is refused before anything else happens.
	 *
	 * @return void
	 */
	public function test_a_user_without_the_capability_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'check_admin_referer' )->never();
		Functions\expect( 'wp_die' )->once()->andThrow( new RuntimeException( 'forbidden' ) );

		$this->expectException( RuntimeException::class );

		$this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ) )->handle();
	}

	/**
	 * A valid capability with a missing or stale nonce is still refused.
	 *
	 * @return void
	 */
	public function test_a_missing_nonce_is_refused(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\expect( 'check_admin_referer' )->once()->andThrow( new RuntimeException( 'nonce' ) );

		$this->expectException( RuntimeException::class );

		$this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ) )->handle();
	}

	/**
	 * The export is the paid row: a Free site is told why instead of getting an empty file.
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
			$this->handler( Entitlement::free() )->handle();
			self::fail( 'a Free plan must not export the log' );
		} catch ( RuntimeException $exception ) {
			self::assertSame( 'locked', $exception->getMessage() );
		}

		self::assertStringContainsString( 'extended retention', $message );
		self::assertStringContainsString( 'Nothing was lost', $message );
	}

	/**
	 * A paying site gets a CSV whose first line names the columns — and no content, ever.
	 *
	 * @return void
	 */
	public function test_a_paid_plan_streams_a_csv_with_the_expected_columns(): void {
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'check_admin_referer' )->justReturn( 1 );
		Functions\when( 'nocache_headers' )->justReturn( null );

		\ob_start();

		$this->handler( Entitlement::of( Plan::Studio, LicenseStatus::Active ) )->handle();

		$csv = (string) \ob_get_clean();

		self::assertStringContainsString( 'created_at,kind,action,score,reasons,subject_hash', $csv );
		self::assertStringNotContainsString( 'comment_content', $csv, 'the export carries aggregates, never content' );
	}

	/**
	 * Handler over a log that cannot reach a database in a unit test (and returns no rows by design).
	 *
	 * @param Entitlement $entitlement Current entitlement.
	 * @return ExportHandler
	 */
	private function handler( Entitlement $entitlement ): ExportHandler {
		$clock = new FrozenClock();

		return new ExportHandler( new WpDecisionLog( $clock, 'salt' ), new WpTranslator(), $entitlement, $clock );
	}
}
