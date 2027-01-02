<?php
/**
 * ADR-077 — the aggregate view: same table, three readings, no new storage.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * Reasons arrive as a comma-separated column, so the counting rule is "once per reason, per row".
 */
final class AnalyticsTest extends WordPressTestCase {

	/**
	 * Fake database with per-query answers.
	 *
	 * @var FakeWpdb|null
	 */
	private ?FakeWpdb $wpdb = null;

	/**
	 * Installs the fake database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = $this->wpdb();
	}

	/**
	 * Removes the fake.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );

		parent::tearDown();
	}

	/**
	 * A row caused by two detectors is counted under both reasons, and the list is sorted.
	 *
	 * @return void
	 */
	public function test_reasons_are_counted_once_each_and_sorted(): void {
		$this->wpdb()->queryResults = array(
			'GROUP BY reasons' => array(
				array(
					'reasons' => 'honeypot,keywords',
					'total'   => '4',
				),
				array(
					'reasons' => 'keywords',
					'total'   => '9',
				),
				array(
					'reasons' => 'disposable_email',
					'total'   => '2',
				),
			),
			'GROUP BY day'     => array(
				array(
					'day'   => '2026-12-10',
					'total' => '6',
				),
				array(
					'day'   => '2026-12-11',
					'total' => '9',
				),
			),
		);

		$analytics = $this->log()->analytics( 30 );

		self::assertSame(
			array(
				'keywords'         => 13,
				'honeypot'         => 4,
				'disposable_email' => 2,
			),
			$analytics['reasons'],
			'keywords appears in two rows and must end up first'
		);
		self::assertSame(
			array(
				'2026-12-10' => 6,
				'2026-12-11' => 9,
			),
			$analytics['daily']
		);
		self::assertSame(
			array(
				'block'  => 3,
				'review' => 1,
			),
			$analytics['actions'],
			'the action summary is reused as-is'
		);
	}

	/**
	 * Rows that do not look like rows are skipped instead of poisoning the counters.
	 *
	 * @return void
	 */
	public function test_malformed_rows_are_ignored(): void {
		$this->wpdb()->queryResults = array(
			'GROUP BY reasons' => array(
				array(
					'reasons' => 'honeypot',
					'total'   => '2',
				),
				array( 'reasons' => 'broken' ),
				array( 'total' => '5' ),
				array(
					'reasons' => ',',
					'total'   => '3',
				),
			),
			'GROUP BY day'     => array(
				array(
					'day'   => '2026-12-11',
					'total' => '1',
				),
				array( 'total' => '4' ),
			),
		);

		$analytics = $this->log()->analytics( 7 );

		self::assertSame( array( 'honeypot' => 2 ), $analytics['reasons'] );
		self::assertSame( array( '2026-12-11' => 1 ), $analytics['daily'] );
	}

	/**
	 * Without a database the view is empty, not an error: the screen must still render.
	 *
	 * @return void
	 */
	public function test_without_a_database_the_view_is_empty(): void {
		unset( $GLOBALS['wpdb'] );

		self::assertSame(
			array(
				'actions' => array(),
				'reasons' => array(),
				'daily'   => array(),
			),
			$this->log()->analytics( 30 )
		);
	}

	/**
	 * The fake database this test installed.
	 *
	 * @return FakeWpdb
	 */
	private function wpdb(): FakeWpdb {
		return $this->wpdb ??= new FakeWpdb();
	}

	/**
	 * Log over the fake clock.
	 *
	 * @return WpDecisionLog
	 */
	private function log(): WpDecisionLog {
		return new WpDecisionLog( new FrozenClock(), 'salt' );
	}
}
