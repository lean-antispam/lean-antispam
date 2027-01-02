<?php
/**
 * The lists screen pages a long list and counts the whole list, not the page.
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
use AntiSpam\Pro\CustomListsPage;
use AntiSpam\Pro\WpCustomListStore;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * Two things can go wrong once the table is sliced: the pager never appears (the screen stops at the
 * hundredth row), or the capacity line starts counting the page instead of the list — a site with
 * 250 patterns would read "100 of 500".
 */
final class CustomListsPageTest extends WordPressTestCase {

	/**
	 * WordPress helpers the screen calls.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'wp_nonce_field' )->justReturn( '' );
		Functions\when( 'admin_url' )->alias( static fn ( string $path = '' ): string => '/wp-admin/' . $path );
		Functions\when( 'add_query_arg' )->alias(
			static function ( $args, $url = '' ): string {
				$pairs = array();

				foreach ( (array) $args as $key => $value ) {
					$pairs[] = $key . '=' . $value;
				}

				return $url . '?' . \implode( '&', $pairs );
			}
		);
	}

	/**
	 * Forgets the fake database.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		$_GET = array();

		parent::tearDown();
	}

	/**
	 * A list longer than a page gets a pager, and the capacity line still talks about the whole list.
	 *
	 * @return void
	 */
	public function test_a_long_list_is_paged_and_counted_whole(): void {
		$html = $this->render( 250 );

		self::assertStringContainsString( 'Page 1 of 3', $html );
		self::assertStringContainsString( 'paged=2', $html );
		self::assertStringContainsString( '250 of 500 patterns stored.', $html, 'capacity must count the list, not the page' );
	}

	/**
	 * Page two asks for the second slice.
	 *
	 * @return void
	 */
	public function test_the_second_page_is_requested_with_an_offset(): void {
		$_GET = array( 'paged' => '2' );

		$html = $this->render( 250 );

		self::assertStringContainsString( 'Page 2 of 3', $html );
		self::assertStringContainsString( 'paged=1', $html );
		self::assertStringContainsString( 'paged=3', $html );
		$queries = $this->db->queries ?? array();

		self::assertNotSame(
			array(),
			\array_filter( $queries, static fn ( string $sql ): bool => \str_contains( $sql, 'LIMIT 100 OFFSET 100' ) ),
			'page two did not ask for the second slice: ' . \implode( ' | ', $queries )
		);
	}

	/**
	 * Renders the screen over a fake database holding `$total` patterns.
	 *
	 * @param int $total Patterns in the list.
	 * @return string
	 */
	private function render( int $total ): string {
		$this->db               = new FakeWpdb();
		$this->db->queryResults = array(
			'ORDER BY id DESC' => array(
				array(
					'id'           => 1,
					'list_kind'    => 'deny',
					'subject_kind' => 'ip',
					'pattern'      => '203.0.113.7',
				),
			),
		);
		$this->db->nextVar      = (string) $total;

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fake database is how a unit test drives the query.
		$GLOBALS['wpdb'] = $this->db;

		$page = new CustomListsPage(
			new WpCustomListStore( new FrozenClock() ),
			new WpTranslator(),
			Entitlement::of( Plan::Solo, LicenseStatus::Active ),
			new \AntiSpam\Pro\ListPolicy(),
			new WpRequestReader()
		);

		\ob_start();

		try {
			$page->render();
		} finally {
			$html = (string) \ob_get_clean();
		}

		return $html;
	}

	/**
	 * The fake database of the last render.
	 *
	 * @var FakeWpdb|null
	 */
	private ?FakeWpdb $db = null;
}
