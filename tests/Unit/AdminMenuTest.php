<?php
/**
 * Docs/WP-UI-PLAN.md U5 — the menu: a Status screen in the free build, a Plan screen only in the add-on.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\AdminSkin;
use AntiSpam\Platform\WordPress\Admin\SettingsPage;
use AntiSpam\Platform\WordPress\Admin\StatusPage;
use AntiSpam\Platform\WordPress\Admin\StatusSection;
use AntiSpam\Pro\PlanPage;
use AntiSpam\Tests\Arch\Support\SourceScanner;
use AntiSpam\Tests\Support\FixedDataFacts;
use AntiSpam\Tests\Support\FixedDecisionLogReader;
use AntiSpam\Tests\Support\FixedSiteFacts;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * Two entries, two owners: the dashboard ships with the free plugin, the plan screen ships with the
 * add-on that sells a plan (Guideline 5 — a catalog build must not carry a menu item for money).
 */
final class AdminMenuTest extends WordPressTestCase {

	/**
	 * The Status screen hangs off the plugin's own menu, with the capability check.
	 *
	 * @return void
	 */
	public function test_the_status_screen_registers_under_the_plugin_menu(): void {
		$page = new StatusPage(
			new StatusSection(
				new FixedDecisionLogReader(),
				new FixedSiteFacts(),
				new InMemorySettingsRepository(),
				new WpTranslator()
			),
			new FixedDecisionLogReader(),
			new InMemorySettingsRepository(),
			new FixedDataFacts(),
			new WpTranslator()
		);

		Functions\expect( 'add_submenu_page' )->once()->with(
			SettingsPage::PAGE,
			\Mockery::type( 'string' ),
			\Mockery::type( 'string' ),
			'manage_options',
			StatusPage::PAGE,
			\Mockery::type( 'array' ),
			0
		);

		$page->addPage();

		self::assertSame( 'antispam-status', StatusPage::PAGE );
		self::assertGreaterThan(
			9, // `SettingsPage::register()` creates the parent menu at priority 9.
			StatusPage::MENU_PRIORITY,
			'the parent menu must exist before the submenu is registered, or WP loses the page hook'
		);
	}

	/**
	 * The Plan screen, too, hangs off the plugin's menu — and lives in the add-on.
	 *
	 * @return void
	 */
	public function test_the_plan_screen_registers_from_the_add_on(): void {
		Functions\expect( 'add_submenu_page' )->once()->with(
			SettingsPage::PAGE,
			\Mockery::type( 'string' ),
			\Mockery::type( 'string' ),
			'manage_options',
			PlanPage::PAGE,
			\Mockery::type( 'array' )
		);

		( new PlanPage( new WpTranslator() ) )->addPage();

		self::assertSame( 'antispam-plan', PlanPage::PAGE );
		self::assertFileExists( SourceScanner::projectRoot() . '/pro/src/PlanPage.php' );
	}

	/**
	 * The free build names no plan screen anywhere: no slug, no class, no menu item.
	 *
	 * @return void
	 */
	public function test_the_free_build_carries_no_plan_screen(): void {
		$hits = array();

		foreach ( SourceScanner::phpFiles( 'src' ) as $file ) {
			if ( 'src/Platform/WordPress/Admin/AdminSkin.php' === SourceScanner::relativePath( $file ) ) {
				// The skin whitelist names every slug on purpose — including the add-on's — so the
				// stylesheet loads on screens this build does not own.
				continue;
			}

			$code = SourceScanner::codeWithoutComments( SourceScanner::read( $file ) );

			if ( \str_contains( $code, 'antispam-plan' ) ) {
				$hits[] = SourceScanner::relativePath( $file );
			}
		}

		self::assertSame( array(), $hits, 'the free plugin must not mention the paid screen' );
	}

	/**
	 * Both new screens inherit the skin — the whitelist is what decides that.
	 *
	 * @return void
	 */
	public function test_the_skin_covers_both_new_screens(): void {
		self::assertContains( 'antispam-status', AdminSkin::SCREEN_SLUGS );
		self::assertContains( 'antispam-plan', AdminSkin::SCREEN_SLUGS );
		self::assertTrue( AdminSkin::ownsScreen( 'lean-antispam_page_antispam-status' ) );
		self::assertTrue( AdminSkin::ownsScreen( 'lean-antispam_page_antispam-plan' ) );
	}
}
