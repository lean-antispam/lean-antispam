<?php
/**
 * ADR-075 — the CSV export against a real WordPress: real nonce, real capability, real table.
 *
 * The unit suite stubs `check_admin_referer`; this is the only place that proves the nonce WordPress
 * actually generates is the one the handler accepts, and that a refused download kills the request
 * instead of sending an empty file.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Pro\ExportHandler;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Shared\SystemClock;

/**
 * `admin-post.php` semantics without the browser: capability, nonce, plan, then rows.
 */
final class ExportTest extends WordPressTestCase {

	/**
	 * Schema and a logged-in administrator per test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Clearing the request between tests: a leaked nonce would hide a missing one.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_REQUEST['_wpnonce'] );
		\wp_set_current_user( 0 );

		parent::tear_down();
	}

	/**
	 * No nonce, no file — even for an administrator.
	 *
	 * @return void
	 */
	public function test_a_missing_nonce_is_refused(): void {
		self::assertSame( 'WPDieException', $this->refusal( $this->handler( Entitlement::of( Plan::Solo, LicenseStatus::Active ) ) ) );
	}

	/**
	 * A valid nonce does not buy a Free site the paid export.
	 *
	 * @return void
	 */
	public function test_a_free_plan_is_refused_even_with_a_valid_nonce(): void {
		$_REQUEST['_wpnonce'] = \wp_create_nonce( ExportHandler::NONCE );

		self::assertSame( 'WPDieException', $this->refusal( $this->handler( Entitlement::free() ) ) );
	}

	/**
	 * A paying site gets the rows it has, as CSV, with no content in them.
	 *
	 * @return void
	 */
	public function test_a_paid_plan_streams_the_log(): void {
		global $wpdb;

		$_REQUEST['_wpnonce'] = \wp_create_nonce( ExportHandler::NONCE );

		$wpdb->query(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name; every value is bound below.
				'INSERT INTO ' . MigrationRunner::table( 'decisions' ) . ' (created_at, kind, action, score, reasons, subject_hash) VALUES (%s, %s, %s, %d, %s, %s)',
				\gmdate( 'Y-m-d H:i:s' ),
				'comment',
				'block',
				95,
				'honeypot,keywords',
				\str_repeat( 'a', 64 )
			)
		);

		\ob_start();

		$this->handler( Entitlement::of( Plan::Studio, LicenseStatus::Active ) )->handle();

		$csv = (string) \ob_get_clean();

		self::assertStringContainsString( 'created_at,kind,action,score,reasons,subject_hash', $csv );
		self::assertStringContainsString( 'comment,block,95,"honeypot,keywords"', $csv );
	}

	/**
	 * Runs a handler that must refuse, and returns the class of the exception WordPress's `wp_die`
	 * raised (the test library turns it into an exception, which is the point of driving the real
	 * handler instead of a stub).
	 *
	 * @param ExportHandler $handler Handler that must refuse.
	 * @return string
	 */
	private function refusal( ExportHandler $handler ): string {
		try {
			$handler->handle();
		} catch ( \Throwable $exception ) {
			return $exception::class;
		}

		self::fail( 'the handler answered a request it had to refuse' );
	}

	/**
	 * Handler wired the way the bootstrap wires it.
	 *
	 * @param Entitlement $entitlement Current entitlement.
	 * @return ExportHandler
	 */
	private function handler( Entitlement $entitlement ): ExportHandler {
		$clock = new SystemClock();

		return new ExportHandler( new WpDecisionLog( $clock, 'salt' ), new WpTranslator(), $entitlement, $clock );
	}
}
