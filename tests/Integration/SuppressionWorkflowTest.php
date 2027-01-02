<?php
/**
 * ADR-076 — the loop that makes the one-click allow list work: log a decision, read the row, suppress
 * that exact hash, and watch the pipeline's own lookup answer "yes".
 *
 * The unit suite proves the gates; this proves the data lines up on a real database — the hash written
 * by `record()`, the kind added by migration 3, and the lookup `isSuppressed()` performs.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Shared\SystemClock;

/**
 * Real WordPress, real MySQL: the column exists, the hash round-trips, the pipeline agrees.
 */
final class SuppressionWorkflowTest extends WordPressTestCase {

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
	 * Migration 3 actually adds the column the screen needs.
	 *
	 * @return void
	 */
	public function test_the_log_records_the_subject_kind(): void {
		self::assertContains( 'subject_kind', $this->column_names( MigrationRunner::table( 'decisions' ) ) );
	}

	/**
	 * A blocked submission can be turned into an allow-list entry from its own log row.
	 *
	 * @return void
	 */
	public function test_a_logged_decision_can_be_suppressed_from_its_row(): void {
		$clock   = new SystemClock();
		$salt    = 'integration-salt';
		$log     = new WpDecisionLog( $clock, $salt );
		$store   = new WpSuppressionStore( $clock, $salt );
		$subject = Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) );
		$context = new Context( 'test', true, 'uk', 'integration', $clock );

		$log->record( $this->blocked(), 'comment', $subject );

		$rows = $log->recent( 30, 10 );

		self::assertCount( 1, $rows, 'the decision was not stored' );
		self::assertSame( 'ip', $rows[0]['subject_kind'] ?? null );
		self::assertSame( $subject->hash( $salt ), $rows[0]['subject_hash'] ?? null );
		self::assertFalse( $store->isSuppressed( $subject, $context ), 'nothing is suppressed yet' );

		$store->suppressHash( $rows[0]['subject_hash'], $rows[0]['subject_kind'], Reason::Suppressed );

		self::assertTrue( $store->isSuppressed( $subject, $context ), 'the pipeline would still score this subject' );
	}

	/**
	 * A hash that is not a hash is refused instead of stored as a row that can never match.
	 *
	 * @return void
	 */
	public function test_a_malformed_hash_is_not_stored(): void {
		global $wpdb;

		$clock = new SystemClock();
		$store = new WpSuppressionStore( $clock, 'integration-salt' );

		$store->suppressHash( 'not-a-hash', 'ip', Reason::Suppressed );

		self::assertSame( 0, $this->row_count( MigrationRunner::table( 'suppressions' ) ) );
		unset( $wpdb );
	}

	/**
	 * A decision that blocks an address.
	 *
	 * @return Decision
	 */
	private function blocked(): Decision {
		return Decision::of(
			Action::Block,
			Score::zero()->add(
				new Detection(
					DetectorKey::fromString( 'honeypot' ),
					90,
					Reason::RateLimited,
					array()
				)
			)
		);
	}
}
