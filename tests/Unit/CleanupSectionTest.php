<?php
/**
 * Docs/WP-UI-PLAN.md U3.2 — the rollback matrix: what can be undone, and what cannot.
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
use AntiSpam\Pro\CleanupSection;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The buttons were always there; what each of them costs was only written in `CleanupHandler`. The
 * screen now says it next to the buttons — reversible, reversible until the trash is emptied, or gone.
 */
final class CleanupSectionTest extends WordPressTestCase {

	/**
	 * A paid site with three pending rows gets the matrix, with the trash window and the count.
	 *
	 * @return void
	 */
	public function test_the_matrix_is_printed_with_every_button(): void {
		$this->stubScreen();
		$html = $this->render( Entitlement::of( Plan::Studio, LicenseStatus::Active, 1 ) );

		self::assertStringContainsString( 'Mark as spam is reversible', $html );
		self::assertStringContainsString( 'Move to trash is reversible until WordPress empties the trash (' . CleanupSection::trashDays() . ' days)', $html );
		self::assertStringContainsString( 'Delete permanently cannot be undone: 3 rows', $html );
		self::assertStringContainsString( 'name="antispam_cleanup_confirm"', $html, 'permanent delete keeps its confirmation field' );
	}

	/**
	 * The trash window is WordPress's own `EMPTY_TRASH_DAYS`, never a number of our own.
	 *
	 * @return void
	 */
	public function test_the_trash_window_is_wordpresss_own(): void {
		self::assertSame( 30, CleanupSection::trashDays() );
	}

	/**
	 * A plan that does not sell the cleanup gets no buttons and no matrix either.
	 *
	 * @return void
	 */
	public function test_a_free_site_gets_no_matrix(): void {
		$this->stubScreen();

		self::assertSame( '', $this->render( Entitlement::free() ) );
	}

	/**
	 * Renders the section over three pending blocked rows.
	 *
	 * @param Entitlement $entitlement Entitlement under test.
	 * @return string
	 */
	private function render( Entitlement $entitlement ): string {
		$wpdb               = new FakeWpdb();
		$wpdb->queryResults = array(
			'scan_candidates' => array(
				array(
					'action' => 'block',
					'state'  => 'pending',
					'total'  => '3',
				),
			),
		);

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = $wpdb;

		$section = new CleanupSection(
			new WpScanCandidateStore( new FrozenClock() ),
			new WpTranslator(),
			$entitlement,
			new WpRequestReader()
		);

		\ob_start();
		$section->render( 'scan-1' );
		$buffered = \ob_get_clean();

		return \is_string( $buffered ) ? $buffered : '';
	}

	/**
	 * The screen the buttons live on, plus the functions the render path calls.
	 *
	 * @return void
	 */
	private function stubScreen(): void {
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => 'https://example.test/wp-admin/' . $path );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'sanitize_key' )->alias(
			static fn ( string $key ): string => (string) \preg_replace( '/[^a-z0-9_\-]/', '', \strtolower( $key ) )
		);
	}
}
