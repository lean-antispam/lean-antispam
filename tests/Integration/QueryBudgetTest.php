<?php
/**
 * T6.21: how much database work one submission costs.
 *
 * `docs/TESTING.md` used to promise "≤ 2 queries per submission" without anything measuring it. The
 * promise is only honest if a test fails when it is broken, so this file counts the queries the
 * plugin itself issues between `pre_comment_approved` priorities 1 and 999 — WordPress' own queries
 * (post lookup, comment insert) are outside that window by construction.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Shared\SystemClock;

/**
 * Query counting around the comment guard.
 */
final class QueryBudgetTest extends WordPressTestCase {

	/**
	 * Ceiling for one submission, measured rather than guessed (MariaDB 10.11, WP 7.2).
	 *
	 * The docs once claimed "≤ 2 queries per submission"; the counter said 2–7. Two features since then
	 * added queries on purpose (ADR-103, ADR-107), so the ceilings are split by path and named:
	 *
	 * - **allow**: 10 — measured on a cold database, which is what a first comment after a deploy looks
	 *   like: the dataset stamp is written once (2), the DNS signal misses its cache and writes the
	 *   transient pair (2), the flood window opens (update + insert + delete, 3), then the suppression
	 *   lookup and the one prepared decision INSERT (ADR-057);
	 * - **blocked**: 11 — the cold worst case: the same allowance plus the second limiter read-back and
	 *   the decision row, measured on a database that has never seen this domain or this code path.
	 *
	 * Both numbers are therefore "cold", and that is the point: a warm figure depends on which test ran
	 * first, and a gate whose value depends on test order is not a gate.
	 *
	 * The numbers are ceilings, not promises: they exist so that a change adding a query fails loudly
	 * instead of quietly making every comment slower. Raising one is a deliberate act that belongs in
	 * the commit message next to the feature that spent it.
	 */
	private const QUERY_BUDGET_ALLOW = 10;

	/**
	 * Ceiling for a blocked submission, which also reads the limiter back.
	 */
	private const QUERY_BUDGET_BLOCKED = 11;

	/**
	 * Schema and WordPress' own comment rules out of the way.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();

		// A real request always carries an address; the guard keys the rate limiter on it, so without
		// one this suite would measure a shorter path than production.
		$_SERVER['REMOTE_ADDR']     = '203.0.113.91';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0';

		\update_option( 'comment_moderation', 0 );
		\update_option( 'comment_previously_approved', 0 );
		\update_option( 'comment_max_links', 0 );
		\add_filter( 'wp_is_comment_flood', '__return_false' );
	}

	/**
	 * Counts the queries the plugin issues while the comment guard decides.
	 *
	 * @param string $email   Author email.
	 * @param string $content Comment body.
	 * @return array{status:string,queries:int,calls:int,statements:array<int,string>}
	 */
	private function measure( string $email, string $content ): array {
		global $wpdb;

		$before     = null;
		$statements = array();
		$calls      = 0;

		// Priority 1 runs before the guard (10), 999 after it: the window contains the guard and
		// nothing of WordPress' own comment handling.
		// Both callbacks must hand the value back: a filter that returns null replaces the approval
		// status with null, and WordPress then decides on its own — the measurement would be of a
		// different submission than the one the guard saw.
		$open = static function ( $approved ) use ( $wpdb, &$before ) {
			$before = (int) $wpdb->num_queries;

			return $approved;
		};

		$close = static function ( $approved ) use ( $wpdb, &$before, &$statements, &$calls ) {
			++$calls;

			if ( null !== $before ) {
				// Every logged entry is array( $query, $duration, $caller ) in modern WordPress.
				foreach ( \array_slice( (array) $wpdb->queries, $before ) as $entry ) {
					$statements[] = (string) ( \is_array( $entry ) ? ( $entry[0] ?? '' ) : $entry );
				}
			}

			return $approved;
		};

		\add_filter( 'pre_comment_approved', $open, 1, 1 );
		\add_filter( 'pre_comment_approved', $close, 999, 1 );

		try {
			$post_id = self::factory()->post->create(
				array(
					'post_title'     => 'Query budget',
					'post_status'    => 'publish',
					'comment_status' => 'open',
				)
			);

			$comment_id = \wp_new_comment(
				array(
					'comment_post_ID'      => $post_id,
					'comment_author'       => 'Visitor',
					'comment_author_email' => $email,
					'comment_author_url'   => '',
					'comment_content'      => $content,
					'comment_author_IP'    => '203.0.113.91',
					'comment_agent'        => 'Mozilla/5.0',
					'comment_type'         => 'comment',
					'comment_parent'       => 0,
					'user_id'              => 0,
				),
				true
			);
		} finally {
			\remove_filter( 'pre_comment_approved', $open, 1 );
			\remove_filter( 'pre_comment_approved', $close, 999 );
		}

		self::assertIsInt( $comment_id, 'the comment was not stored: ' . ( \is_wp_error( $comment_id ) ? $comment_id->get_error_message() : 'unknown reason' ) );

		// The row, not the cached object: the decision is what landed in the table.
		$status = (string) $wpdb->get_var(
			$wpdb->prepare( 'SELECT comment_approved FROM %i WHERE comment_ID = %d', $wpdb->comments, $comment_id )
		);

		return array(
			'status'     => $status,
			'queries'    => \count( $statements ),
			'calls'      => $calls,
			'statements' => \array_values( \array_map( 'strval', $statements ) ),
		);
	}

	/**
	 * A clean comment stays inside the budget (T6.21).
	 *
	 * @return void
	 */
	public function test_a_clean_comment_fits_the_query_budget(): void {
		$result = $this->measure( 'reader@example.com', 'A thoughtful reply about the migration section.' );

		self::assertSame( '1', $result['status'] );
		self::assertLessThanOrEqual(
			self::QUERY_BUDGET_ALLOW,
			$result['queries'],
			"a clean comment cost {$result['queries']} queries over {$result['calls']} filter calls:\n" . \implode( "\n", $result['statements'] )
		);

		// Nothing writes a decision for a comment that is published.
		foreach ( $result['statements'] as $statement ) {
			self::assertStringNotContainsString( 'antispam_decisions', $statement, 'a clean comment wrote a decision row' );
		}
	}

	/**
	 * A blocked comment costs the same plus the row that records why (T6.21).
	 *
	 * @return void
	 */
	public function test_a_blocked_comment_fits_the_query_budget(): void {
		$result = $this->measure(
			'budget@mailinator.com',
			'Buy cheap viagra casino online payday loan http://spam-one.example http://spam-two.example http://spam-three.example'
		);

		self::assertSame(
			'spam',
			$result['status'],
			"status was {$result['status']} after {$result['queries']} queries:\n" . \implode( "\n", $result['statements'] )
		);
		self::assertLessThanOrEqual(
			self::QUERY_BUDGET_BLOCKED,
			$result['queries'],
			"a blocked comment cost {$result['queries']} queries:\n" . \implode( "\n", $result['statements'] )
		);

		$writes = \array_filter(
			$result['statements'],
			static fn ( string $statement ): bool => (bool) \preg_match( '/^\s*INSERT\s+INTO\s+\S*antispam_decisions/i', $statement )
		);

		self::assertCount( 1, $writes, 'the blocked comment did not write exactly one decision row' );
	}

	/**
	 * The same submission decided twice in one request costs nothing the second time (T6.22).
	 *
	 * This is the property behind the numbers above: WordPress applies `pre_comment_approved` twice,
	 * and the guard remembers the answer for the request instead of repeating the lookup, the limiter
	 * statement and the decision write (ADR-057).
	 *
	 * @return void
	 */
	public function test_a_repeated_decision_inside_one_request_is_free(): void {
		global $wpdb;

		$data = array(
			'comment_post_ID'      => self::factory()->post->create(),
			'comment_author'       => 'Visitor',
			'comment_author_email' => 'repeat@mailinator.com',
			'comment_author_url'   => '',
			'comment_content'      => 'Buy cheap viagra casino online payday loan http://spam-one.example http://spam-two.example http://spam-three.example repeated',
			'comment_author_IP'    => '203.0.113.92',
			'comment_agent'        => 'Mozilla/5.0',
			'comment_type'         => 'comment',
			'comment_parent'       => 0,
			'user_id'              => 0,
		);

		$first = \apply_filters( 'pre_comment_approved', 1, $data );

		self::assertSame( 'spam', $first, 'the setup expected a blocked decision' );

		$before = (int) $wpdb->num_queries;
		$second = \apply_filters( 'pre_comment_approved', 1, $data );
		$after  = (int) $wpdb->num_queries;

		self::assertSame( $first, $second, 'the second application returned a different decision' );
		self::assertSame( 0, $after - $before, 'the second application went back to the database' );
	}

	/**
	 * The allow path costs no scoring writes either (T6.21).
	 *
	 * @return void
	 */
	public function test_a_suppressed_comment_does_not_write_a_decision(): void {
		$clock = new SystemClock();

		( new WpSuppressionStore( $clock, \wp_salt( 'antispam' ) ) )->suppress(
			Subject::fromEmail( EmailAddress::fromString( 'budget@mailinator.com' ) ),
			new Context( 'integration', false, 'en_US', 'req-budget', $clock ),
			Reason::Suppressed
		);

		$result = $this->measure(
			'budget@mailinator.com',
			'Buy cheap viagra casino online payday loan http://spam-one.example http://spam-two.example http://spam-three.example plus one'
		);

		self::assertSame( '1', $result['status'], 'the suppressed address was not let through' );
		self::assertLessThanOrEqual( self::QUERY_BUDGET_ALLOW, $result['queries'] );

		foreach ( $result['statements'] as $statement ) {
			self::assertStringNotContainsString( 'antispam_decisions', $statement, 'the allow path wrote a decision row' );
		}
	}
}
