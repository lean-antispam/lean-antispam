<?php
/**
 * ADR-078 — the site's own lists on a real database: add, match, import, cap, remove.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Pro\Boot;
use AntiSpam\Pro\WpCustomListStore;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\SubmissionBuilder;

/**
 * The matching is pure PHP, but the rows are real: this is where `INSERT IGNORE`, the unique key and
 * the limit are actually exercised.
 */
final class CustomListsTest extends WordPressTestCase {

	/**
	 * Schema per test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();
		// The lists table is the add-on's migration with its own version option (ADR-085), so a real
		// database here has to run the add-on's activation too.
		Boot::activate();
	}

	/**
	 * The table exists with the unique key that makes importing twice a no-op.
	 *
	 * @return void
	 */
	public function test_the_lists_table_has_its_unique_key(): void {
		$table = MigrationRunner::table( 'lists' );

		self::assertTrue( $this->table_exists( $table ) );
		self::assertContains( 'pattern_unique', $this->index_names( $table ) );
	}

	/**
	 * A deny pattern matches the submission it was written for.
	 *
	 * @return void
	 */
	public function test_a_deny_pattern_matches(): void {
		$store = $this->store();

		self::assertTrue( $store->add( WpCustomListStore::DENY, 'email', '*@spam.example' ) );

		$caught = SubmissionBuilder::comment()->withEmail( 'bot@spam.example' )->build();
		$clean  = SubmissionBuilder::comment()->withEmail( 'reader@example.org' )->build();

		self::assertSame( array( '*@spam.example' ), $store->denies( $caught ) );
		self::assertSame( array(), $store->denies( $clean ) );
	}

	/**
	 * The allow list answers for a domain, and an unrelated address is not allowed by accident.
	 *
	 * @return void
	 */
	public function test_an_allow_pattern_matches_the_domain(): void {
		$store = $this->store();

		self::assertTrue( $store->add( WpCustomListStore::ALLOW, 'domain', 'ok.example' ) );

		self::assertTrue( $store->allows( SubmissionBuilder::comment()->withEmail( 'someone@ok.example' )->build() ) );
		self::assertFalse( $store->allows( SubmissionBuilder::comment()->withEmail( 'someone@not-ok.example' )->build() ) );
	}

	/**
	 * Import adds the valid lines, skips the invalid ones, and is idempotent.
	 *
	 * @return void
	 */
	public function test_import_is_validated_and_idempotent(): void {
		$store = $this->store();

		$csv = "# a comment\n"
			. "deny,email,*@spam.example\n"
			. "allow,domain,ok.example\n"
			. "deny,user_agent,*curl*\n"
			. "deny,nonsense,*@x.example\n"
			. "garbage line\n";

		$first = $store->import( $csv, \PHP_INT_MAX );

		self::assertSame( 3, $first['added'] );
		self::assertSame( 2, $first['skipped'] );
		self::assertSame( 3, $store->count() );

		$second = $store->import( $csv, \PHP_INT_MAX );

		self::assertSame( 0, $second['added'], 'the unique key makes a second import a no-op' );
		self::assertSame( 3, $store->count() );
	}

	/**
	 * The capacity handed in by the caller is respected, and the overflow is reported.
	 *
	 * @return void
	 */
	public function test_import_stops_at_the_capacity(): void {
		$store = $this->store();
		$csv   = "deny,email,*@a.example\ndeny,email,*@b.example\ndeny,email,*@c.example\n";

		$outcome = $store->import( $csv, 2 );

		self::assertSame( 2, $outcome['added'] );
		self::assertSame( 1, $outcome['over'] );
		self::assertSame( 2, $store->count() );
	}

	/**
	 * A row can be removed by id, and a bad id changes nothing.
	 *
	 * @return void
	 */
	public function test_delete_removes_one_row(): void {
		$store = $this->store();

		$store->add( WpCustomListStore::DENY, 'ip', '203.0.113.7' );
		$store->add( WpCustomListStore::DENY, 'ip', '203.0.113.8' );

		$entries = $store->entries();
		$target  = 0;

		foreach ( $entries as $entry ) {
			if ( '203.0.113.8' === $entry['pattern'] ) {
				$target = $entry['id'];
			}
		}

		self::assertGreaterThan( 0, $target );
		self::assertTrue( $store->delete( $target ) );
		self::assertSame( 1, $store->count() );
		self::assertFalse( $store->delete( 0 ), 'a bad id is refused, not deleted blindly' );
	}

	/**
	 * The screen reads the list a page at a time, so `entries()` takes an offset and two pages never
	 * hand back the same row.
	 *
	 * @return void
	 */
	public function test_entries_can_be_paged(): void {
		$store = $this->store();

		foreach ( array( '203.0.113.1', '203.0.113.2', '203.0.113.3' ) as $pattern ) {
			$store->add( WpCustomListStore::DENY, 'ip', $pattern );
		}

		$first  = $store->entries( 2, 0 );
		$second = $store->entries( 2, 2 );

		self::assertCount( 2, $first );
		self::assertCount( 1, $second );
		self::assertSame( array(), \array_intersect( \array_column( $first, 'pattern' ), \array_column( $second, 'pattern' ) ), 'a row showed up on both pages' );
		self::assertSame( 3, $store->count(), 'paging must not change the total the capacity line reads' );
	}

	/**
	 * A malformed pattern never reaches the database.
	 *
	 * @return void
	 */
	public function test_invalid_rows_are_refused(): void {
		$store = $this->store();

		self::assertFalse( $store->add( WpCustomListStore::DENY, 'nonsense', 'x' ), 'unknown subject kind' );
		self::assertFalse( $store->add( 'maybe', 'email', 'x@example.com' ), 'unknown list' );
		self::assertFalse( $store->add( WpCustomListStore::DENY, 'email', '   ' ), 'empty pattern' );
		self::assertSame( 0, $store->count() );
	}

	/**
	 * Store over the real tables.
	 *
	 * @return WpCustomListStore
	 */
	private function store(): WpCustomListStore {
		return new WpCustomListStore( new SystemClock() );
	}
}
