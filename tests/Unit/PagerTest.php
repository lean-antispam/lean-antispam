<?php
/**
 * The admin pager: links, no JavaScript, and nothing at all while the table fits on one page.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\Pager;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * One pager for the log, the scan list and the custom lists — the arithmetic and the markup are the
 * whole class, so they are tested once here and the screens only prove they pass the right numbers.
 */
final class PagerTest extends WordPressTestCase {

	/**
	 * WordPress helpers the pager calls.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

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
	 * A table that fits on one page gets no pager at all.
	 *
	 * @return void
	 */
	public function test_a_short_table_prints_nothing(): void {
		self::assertSame( '', $this->pager( 1, 100 ) );
		self::assertSame( '', $this->pager( 1, 0 ) );
	}

	/**
	 * The first page has a next link and no previous one; the middle has both.
	 *
	 * @return void
	 */
	public function test_the_links_follow_the_page_number(): void {
		$first = $this->pager( 1, 250 );

		self::assertStringContainsString( 'Page 1 of 3', $first );
		self::assertStringContainsString( '250 rows', $first );
		self::assertStringContainsString( 'paged=2', $first );
		self::assertStringNotContainsString( 'Previous', $first, 'nothing to go back to from the first page' );

		$middle = $this->pager( 2, 250 );

		self::assertStringContainsString( 'paged=1', $middle );
		self::assertStringContainsString( 'paged=3', $middle );
		self::assertStringContainsString( 'Previous', $middle );
		self::assertStringContainsString( 'Next', $middle );

		$last = $this->pager( 3, 250 );

		self::assertStringContainsString( 'Page 3 of 3', $last );
		self::assertStringContainsString( 'Previous', $last );
		self::assertStringNotContainsString( 'Next', $last );
	}

	/**
	 * A page number past the end is clamped to the last page, not turned into an empty table.
	 *
	 * @return void
	 */
	public function test_a_page_past_the_end_is_clamped(): void {
		$html = $this->pager( 99, 250 );

		self::assertStringContainsString( 'Page 3 of 3', $html );
		self::assertStringNotContainsString( 'paged=100', $html );
	}

	/**
	 * The query argument is read defensively: junk is page one, and nobody gets a negative offset.
	 *
	 * @return void
	 */
	public function test_the_request_page_is_sanitised(): void {
		$_GET = array( Pager::QUERY_ARG => '3' );

		try {
			self::assertSame( 3, Pager::current( new WpRequestReader() ) );

			foreach ( array( '', 'abc', '0', '-2' ) as $junk ) {
				$_GET = array( Pager::QUERY_ARG => $junk );

				self::assertSame( 1, Pager::current( new WpRequestReader() ), 'junk must read as the first page: ' . $junk );
			}
		} finally {
			$_GET = array();
		}
	}

	/**
	 * Offsets and page counts.
	 *
	 * @return void
	 */
	public function test_the_arithmetic(): void {
		self::assertSame( 0, Pager::offset( 1, 100 ) );
		self::assertSame( 200, Pager::offset( 3, 100 ) );
		self::assertSame( 0, Pager::offset( 0, 100 ), 'page zero is still the first page' );
		self::assertSame( 1, Pager::pages( 0, 100 ), 'an empty table is one page' );
		self::assertSame( 1, Pager::pages( 100, 100 ) );
		self::assertSame( 2, Pager::pages( 101, 100 ) );
	}

	/**
	 * Renders the pager for a table of `$total` rows.
	 *
	 * @param int $page  Page number.
	 * @param int $total Rows in the table.
	 * @return string
	 */
	private function pager( int $page, int $total ): string {
		\ob_start();
		Pager::render( 'antispam-log', $page, $total, new WpTranslator() );

		return (string) \ob_get_clean();
	}
}
