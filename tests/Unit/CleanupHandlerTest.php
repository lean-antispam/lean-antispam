<?php
/**
 * PN-7 of docs/PAID-NOTICES.md: the cleanup answers the click — a stale scan is not "a paid feature", and
 * a finished run says how many rows changed.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpScanCandidateStore;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Pro\CleanupHandler;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use RuntimeException;

/**
 * The handler is the write path of `bulk_cleanup`: capability, nonce, plan, then the candidates. With
 * no database in a unit test the candidate table answers "nothing pending", which is exactly the
 * "cleanup finished with nothing left" case the flag has to describe.
 */
final class CleanupHandlerTest extends WordPressTestCase {

	/**
	 * Handler on a paid plan, with the request fields a test needs.
	 *
	 * @param array<string,string> $post Posted fields.
	 * @return CleanupHandler
	 */
	private function handler( array $post = array() ): CleanupHandler {
		$_POST = $post;

		return new CleanupHandler(
			new WpScanCandidateStore( new FrozenClock() ),
			new WpRequestReader(),
			new WpTranslator(),
			Entitlement::of( Plan::Studio, LicenseStatus::Active, 1 )
		);
	}

	/**
	 * Boots the shared stubs plus the one `WpRequestReader` needs for a POSTed key.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'sanitize_key' )->alias(
			static fn ( string $key ): string => (string) \preg_replace( '/[^a-z0-9_\-]/', '', \strtolower( $key ) )
		);
	}

	/**
	 * Tears the fake request down so no other test sees it.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$_POST = array();

		parent::tearDown();
	}

	/**
	 * PN-7: a request without a usable scan id is a 400 that says the scan expired — never "this
	 * feature is part of the Solo, Studio and Agency plans", which is untrue for the site reading it.
	 *
	 * @return void
	 */
	public function test_a_stale_scan_is_refused_as_expired_not_as_unpaid(): void {
		Functions\when( 'check_admin_referer' )->justReturn( true );

		$said = '';

		Functions\when( 'wp_die' )->alias(
			static function ( string $message = '' ) use ( &$said ): void {
				$said = $message;

				throw new RuntimeException( 'wp_die' );
			}
		);

		try {
			$this->handler()->handle();
			self::fail( 'a request without a scan id was not refused' );
		} catch ( RuntimeException $expected ) {
			unset( $expected );
		}

		self::assertStringContainsString( 'scan result has expired', $said );
		self::assertStringNotContainsString( 'Solo, Studio and Agency', $said );
	}

	/**
	 * PN-7: a finished run carries the count back to the screen in the redirect.
	 *
	 * @return void
	 */
	public function test_a_finished_cleanup_reports_its_count(): void {
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias(
			static function ( array $args, string $url ): string {
				return $url . '?' . \http_build_query( $args );
			}
		);

		$redirect = '';

		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);

		$this->handler( array( 'antispam_cleanup_scan' => 'scan-0001' ) )->handle();

		self::assertStringContainsString( 'page=antispam-history', $redirect );
		self::assertStringContainsString( CleanupHandler::DONE_FLAG . '=0', $redirect );
	}
}
