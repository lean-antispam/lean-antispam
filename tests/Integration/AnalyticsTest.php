<?php
/**
 * ADR-077 — the aggregate view on a real database: two GROUP BY queries, no second storage.
 *
 * The unit suite stubs the queries; this proves MySQL answers them the way the parser expects —
 * a comma-separated `reasons` column counted per reason, and days bucketed by `DATE(created_at)`.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Shared\SystemClock;

/**
 * Real WordPress, real MySQL.
 */
final class AnalyticsTest extends WordPressTestCase {

	/**
	 * Schema per test.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();
	}

	/**
	 * Reasons are counted once per row, and both days are reported in order.
	 *
	 * @return void
	 */
	public function test_the_aggregates_match_the_rows_that_were_written(): void {
		global $wpdb;

		$table = MigrationRunner::table( 'decisions' );
		$today = \gmdate( 'Y-m-d H:i:s' );

		foreach ( array( 'honeypot', 'honeypot', 'keywords,honeypot', 'disposable_email' ) as $reasons ) {
			$wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name; every value is bound below.
					'INSERT INTO ' . $table . ' (created_at, kind, action, score, reasons, subject_hash, subject_kind) VALUES (%s, %s, %s, %d, %s, %s, %s)',
					$today,
					'comment',
					'block',
					90,
					$reasons,
					'',
					''
				)
			);
		}

		$analytics = ( new WpDecisionLog( new SystemClock(), 'salt' ) )->analytics( 30 );

		self::assertSame( 4, $analytics['actions']['block'] ?? 0 );
		self::assertSame( 3, $analytics['reasons']['honeypot'] ?? 0, 'two rows plus the shared row' );
		self::assertSame( 1, $analytics['reasons']['keywords'] ?? 0 );
		self::assertSame( 1, $analytics['reasons']['disposable_email'] ?? 0 );
		self::assertArrayHasKey( \gmdate( 'Y-m-d' ), $analytics['daily'] );
		self::assertSame( 4, $analytics['daily'][ \gmdate( 'Y-m-d' ) ] );
	}

	/**
	 * A degraded verdict is a number the status screen prints: an allow row whose reason is
	 * `provider_degraded` counts once per row, and rows outside the window do not count (ADR-270).
	 *
	 * @return void
	 */
	public function test_a_degraded_allow_row_is_counted_once_and_only_inside_the_window(): void {
		global $wpdb;

		$table = MigrationRunner::table( 'decisions' );
		$today = \gmdate( 'Y-m-d H:i:s' );
		$old   = \gmdate( 'Y-m-d H:i:s', \time() - 60 * \DAY_IN_SECONDS );

		$rows = array(
			array( $today, 'allow', 'provider_degraded' ),
			array( $today, 'allow', 'provider_degraded' ),
			array( $today, 'allow', 'keyword_score,provider_degraded' ),
			array( $old, 'allow', 'provider_degraded' ),
		);

		foreach ( $rows as $row ) {
			$wpdb->query(
				$wpdb->prepare(
					// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name; every value is bound below.
					'INSERT INTO ' . $table . ' (created_at, kind, action, score, reasons, subject_hash, subject_kind) VALUES (%s, %s, %s, %d, %s, %s, %s)',
					$row[0],
					'comment',
					$row[1],
					50,
					$row[2],
					'',
					''
				)
			);
		}

		$analytics = ( new WpDecisionLog( new SystemClock(), 'salt' ) )->analytics( 30 );

		self::assertSame( 3, $analytics['reasons']['provider_degraded'] ?? 0, 'the fallback counter must count degraded allows once each' );
		self::assertSame( 3, $analytics['actions']['allow'] ?? 0, 'the old row fell outside the window' );
	}
}
