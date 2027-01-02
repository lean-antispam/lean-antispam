<?php
/**
 * The two backup routes: capability before nonce, a refused upload that says why, and a download
 * that is our own file format (docs/WP-UI-PLAN.md U3.3).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\BackupHandler;
use AntiSpam\Platform\WordPress\Admin\StatusPage;
use AntiSpam\Platform\WordPress\Support\SiteBackup;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * A visitor without `manage_options` learns nothing, a nonce is required, and a file that is not a
 * backup is refused with a code the screen turns into a sentence.
 */
final class BackupHandlerTest extends WordPressTestCase {

	/**
	 * Boots what the handler needs: JSON, a fake database and the redirect target.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'wp_json_encode' )->alias( static fn ( $value ): string => (string) \json_encode( $value ) );
		Functions\when( 'admin_url' )->justReturn( 'https://example.test/wp-admin/admin.php' );
		Functions\when( 'nocache_headers' )->justReturn( null );

		$wpdb = new FakeWpdb();

		$wpdb->queryResults = array(
			'antispam_decisions' => array( array( 'id' => '1' ) ),
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = $wpdb;
	}

	/**
	 * `wp_safe_redirect` is how both routes come back; the URL is what a test asserts on.
	 *
	 * @param string $redirect Captured URL.
	 * @return void
	 */
	private function captureRedirect( string &$redirect ): void {
		$redirect = '';

		Functions\when( 'add_query_arg' )->alias(
			static function ( array $args, string $url ): string {
				return $url . '?' . \http_build_query( $args );
			}
		);
		Functions\when( 'wp_safe_redirect' )->alias(
			static function ( string $url ) use ( &$redirect ): void {
				$redirect = $url;
			}
		);
	}

	/**
	 * A restore without an uploaded file changes nothing and comes back with the upload reason.
	 *
	 * @return void
	 */
	public function test_a_restore_without_a_file_writes_nothing(): void {
		$redirect = '';

		$this->captureRedirect( $redirect );

		Functions\expect( 'check_admin_referer' )->once()->with( BackupHandler::NONCE_RESTORE, BackupHandler::NONCE_FIELD );

		( $this->handler() )->handleRestore();

		self::assertStringContainsString( 'page=' . StatusPage::PAGE, $redirect );
		self::assertStringContainsString( 'antispam_data=restore_failed', $redirect );
		self::assertStringContainsString( 'antispam_reason=upload', $redirect );
		self::assertNull( \get_option( SiteBackup::SNAPSHOT_OPTION, null ) );
	}

	/**
	 * A file that is not our JSON is refused with the `invalid` code, and nothing is written.
	 *
	 * @return void
	 */
	public function test_a_foreign_file_is_refused_with_a_reason(): void {
		$redirect = '';
		$file     = (string) \tempnam( \sys_get_temp_dir(), 'antispam-backup' );

		\file_put_contents( $file, '{"hello":"world"}' );

		$this->captureRedirect( $redirect );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'sanitize_file_name' )->alias( static fn ( string $name ): string => $name );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test posts the upload itself.
		$_FILES[ BackupHandler::FILE_FIELD ] = array(
			'name'     => 'backup.json',
			'tmp_name' => $file,
			'error'    => 0,
		);

		try {
			( $this->handler() )->handleRestore();
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- cleaning up the test's own superglobal.
			$_FILES = array();
			\unlink( $file );
		}

		self::assertStringContainsString( 'antispam_data=restore_failed', $redirect );
		self::assertStringContainsString( 'antispam_reason=invalid', $redirect );
		self::assertNull( \get_option( SiteBackup::SNAPSHOT_OPTION, null ), 'a refused file leaves no trace' );
	}

	/**
	 * Our own file is restored and the redirect carries the counters of what came back.
	 *
	 * @return void
	 */
	public function test_a_valid_file_is_restored_and_reports_the_counters(): void {
		$redirect = '';
		$file     = (string) \tempnam( \sys_get_temp_dir(), 'antispam-backup' );

		\file_put_contents(
			$file,
			(string) \json_encode(
				array(
					'format'  => SiteBackup::FORMAT,
					'version' => 1,
					'options' => array( 'antispam_version' => '1.2.0' ),
					'tables'  => array(
						'decisions' => array(
							'rows' => array(
								array(
									'id'     => '1',
									'action' => 'block',
								),
							),
						),
					),
				)
			)
		);

		$this->captureRedirect( $redirect );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'sanitize_file_name' )->alias( static fn ( string $name ): string => $name );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test posts the upload itself.
		$_FILES[ BackupHandler::FILE_FIELD ] = array(
			'name'     => 'backup.json',
			'tmp_name' => $file,
			'error'    => 0,
		);

		try {
			( $this->handler() )->handleRestore();
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- cleaning up the test's own superglobal.
			$_FILES = array();
			\unlink( $file );
		}

		self::assertStringContainsString( 'antispam_data=restored', $redirect );
		self::assertStringContainsString( 'antispam_rows=1', $redirect );
		self::assertStringContainsString( 'antispam_options=1', $redirect );
		self::assertSame( '1.2.0', \get_option( 'antispam_version' ) );
	}

	/**
	 * The download is the file the restore accepts: our format marker, a version, and no secret.
	 *
	 * @return void
	 */
	public function test_the_download_is_our_own_format(): void {
		Functions\when( 'check_admin_referer' )->justReturn( true );

		\update_option( SiteBackup::SNAPSHOT_OPTION, (string) \json_encode( array( 'format' => 'old' ) ), false );

		\ob_start();
		( $this->handler() )->handleExport();
		$printed = (string) \ob_get_clean();

		$decoded = \json_decode( $printed, true );

		self::assertIsArray( $decoded );
		self::assertSame( SiteBackup::FORMAT, $decoded['format'] ?? '' );
		self::assertSame( SiteBackup::VERSION, $decoded['version'] ?? 0 );
		self::assertArrayHasKey( 'tables', $decoded );
		self::assertArrayNotHasKey( SiteBackup::SNAPSHOT_OPTION, $decoded['options'] ?? array() );

		\ob_start();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the test sets the query flag itself.
		$_GET[ BackupHandler::SOURCE_FIELD ] = 'pre';

		try {
			( $this->handler() )->handleExport();
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- cleaning up the test's own superglobal.
			$_GET = array();
		}

		$pre = \json_decode( (string) \ob_get_clean(), true );

		self::assertSame( 'old', $pre['format'] ?? '', 'the pre-restore copy is what the flag asks for' );
	}

	/**
	 * Without `manage_options` both routes stop at the capability: `wp_die` 403, and the nonce is never
	 * even looked at (so a visitor learns nothing about it).
	 *
	 * @return void
	 */
	public function test_a_visitor_without_the_capability_is_stopped_before_the_nonce(): void {
		Functions\when( 'current_user_can' )->justReturn( false );
		Functions\expect( 'check_admin_referer' )->never();
		Functions\when( 'wp_die' )->alias(
			static function (): void {
				throw new \RuntimeException( 'wp_die' );
			}
		);

		$handler = $this->handler();

		foreach ( array( 'export', 'restore' ) as $route ) {
			$died = false;

			try {
				'export' === $route ? $handler->handleExport() : $handler->handleRestore();
			} catch ( \RuntimeException $exception ) {
				$died = 'wp_die' === $exception->getMessage();
			}

			self::assertTrue( $died, $route . ' let a visitor through' );
		}
	}

	/**
	 * Asking for the pre-restore copy when there is none is a 404, not an empty file.
	 *
	 * @return void
	 */
	public function test_the_pre_restore_copy_without_a_copy_is_a_404(): void {
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'wp_die' )->alias(
			static function (): void {
				throw new \RuntimeException( 'wp_die' );
			}
		);

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the test sets the query flag itself.
		$_GET[ BackupHandler::SOURCE_FIELD ] = 'pre';

		$died = false;

		try {
			( $this->handler() )->handleExport();
		} catch ( \RuntimeException $exception ) {
			$died = 'wp_die' === $exception->getMessage();
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- cleaning up the test's own superglobal.
			$_GET = array();
		}

		self::assertTrue( $died );
	}

	/**
	 * An upload PHP refused (too big, partial) is never read: the screen hears the upload reason.
	 *
	 * @return void
	 */
	public function test_a_failed_upload_writes_nothing(): void {
		$redirect = '';

		$this->captureRedirect( $redirect );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'sanitize_file_name' )->alias( static fn ( string $name ): string => $name );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test posts the upload itself.
		$_FILES[ BackupHandler::FILE_FIELD ] = array(
			'name'     => 'backup.json',
			'tmp_name' => '/nonexistent/upload',
			'error'    => \UPLOAD_ERR_INI_SIZE,
		);

		try {
			( $this->handler() )->handleRestore();
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- cleaning up the test's own superglobal.
			$_FILES = array();
		}

		self::assertStringContainsString( 'antispam_data=restore_failed', $redirect );
		self::assertStringContainsString( 'antispam_reason=upload', $redirect );
		self::assertNull( \get_option( SiteBackup::SNAPSHOT_OPTION, null ) );
	}

	/**
	 * A file whose tables were cut at export time brings that fact back to the screen.
	 *
	 * @return void
	 */
	public function test_a_cut_file_is_flagged_on_the_way_back(): void {
		$redirect = '';
		$file     = (string) \tempnam( \sys_get_temp_dir(), 'antispam-backup' );

		\file_put_contents(
			$file,
			(string) \json_encode(
				array(
					'format'  => SiteBackup::FORMAT,
					'version' => 1,
					'options' => array(),
					'tables'  => array(
						'decisions' => array(
							'rows'      => array( array( 'id' => '1' ) ),
							'truncated' => true,
						),
					),
				)
			)
		);

		$this->captureRedirect( $redirect );
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'sanitize_file_name' )->alias( static fn ( string $name ): string => $name );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the test posts the upload itself.
		$_FILES[ BackupHandler::FILE_FIELD ] = array(
			'name'     => 'backup.json',
			'tmp_name' => $file,
			'error'    => 0,
		);

		try {
			( $this->handler() )->handleRestore();
		} finally {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- cleaning up the test's own superglobal.
			$_FILES = array();
			\unlink( $file );
		}

		self::assertStringContainsString( 'antispam_data=restored', $redirect );
		self::assertStringContainsString( 'antispam_truncated=1', $redirect );
	}

	/**
	 * The handler on a plan that sells the file (Studio), with the default clock.
	 *
	 * @return BackupHandler
	 */
	private function handler(): BackupHandler {
		return new BackupHandler( new WpTranslator(), new WpRequestReader(), null, null, Entitlement::of( Plan::Studio, LicenseStatus::Active, 10 ) );
	}

	/**
	 * On a plan that does not sell the file the route refuses after the nonce — the screen shows no
	 * control, and a hand-built POST gets the same answer (ADR-267).
	 *
	 * @return void
	 */
	public function test_a_free_site_cannot_download_the_backup(): void {
		Functions\when( 'check_admin_referer' )->justReturn( true );
		Functions\when( 'wp_die' )->alias(
			static function (): void {
				throw new \RuntimeException( 'wp_die' );
			}
		);

		$free = new BackupHandler( new WpTranslator(), new WpRequestReader(), null, null, Entitlement::of( Plan::Free, LicenseStatus::Active, 1 ) );
		$died = false;

		try {
			$free->handleExport();
		} catch ( \RuntimeException $exception ) {
			$died = 'wp_die' === $exception->getMessage();
		}

		self::assertTrue( $died, 'a free site downloaded the backup' );
	}
}
