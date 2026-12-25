<?php
/**
 * `wp antispam explain` reads one decision by id (ADR-099).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

/**
 * A read that returns the wrong row would make `explain` confidently wrong, so the query shape matters
 * as much as the value: the id must be bound, never interpolated, and the breakdown columns must be
 * selected (P7.1 added them; without them the explanation has nothing to show).
 */
final class DecisionLogFindTest extends TestCase {

	/**
	 * Installs the fake database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();
	}

	/**
	 * The row the database has is the row `explain` gets, with its breakdown intact.
	 *
	 * @return void
	 */
	public function test_find_returns_the_row_with_its_breakdown(): void {
		$GLOBALS['wpdb']->nextRow = array(
			'id'           => '42',
			'created_at'   => '2026-12-10 10:00:00',
			'kind'         => 'comment',
			'action'       => 'allow',
			'would_action' => 'block',
			'score'        => '75',
			'reasons'      => 'honeypot',
			'detectors'    => 'honeypot.field:85',
		);

		$row = ( new WpDecisionLog( new FrozenClock(), 'salt' ) )->find( 42 );

		self::assertIsArray( $row );
		self::assertSame( 'block', $row['would_action'] );
		self::assertSame( 'honeypot.field:85', $row['detectors'] );

		$query = (string) ( $GLOBALS['wpdb']->queries[0] ?? '' );
		self::assertStringContainsString( 'FROM wp_antispam_decisions', $query );
		self::assertStringContainsString( 'WHERE id = 42', $query );
		self::assertStringContainsString( 'detectors', $query );
	}

	/**
	 * A missing row and a nonsense id are both "no such decision", never an exception.
	 *
	 * @return void
	 */
	public function test_find_returns_null_for_a_missing_row_or_a_bad_id(): void {
		$log = new WpDecisionLog( new FrozenClock(), 'salt' );

		self::assertNull( $log->find( 7 ) );
		self::assertNull( $log->find( 0 ) );
		self::assertNull( $log->find( -3 ) );
	}
}
