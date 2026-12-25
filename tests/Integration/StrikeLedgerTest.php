<?php
/**
 * The paid detectors on real tables: three strikes and the same paragraph again (ADR-094).
 *
 * The unit suite proves the detectors against an in-memory ledger, which cannot show that the SQL
 * `StrikeLedger` builds is accepted by MySQL, that the fingerprint it counts is the one the guard
 * writes, or that a missing table answers zero instead of taking the site down.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Support\ContentFingerprint;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Pro\CampaignHashDetector;
use AntiSpam\Pro\RepeatOffenderDetector;
use AntiSpam\Pro\StrikeLedger;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\AddonPresence;
use AntiSpam\Tests\Support\SubmissionBuilder;

/**
 * What the ledger counts, and what the two detectors make of the count.
 */
final class StrikeLedgerTest extends WordPressTestCase {

	/**
	 * Schema and the add-on's detectors.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		AddonPresence::skipIfMissing( $this );

		Installer::activate();
	}

	/**
	 * Only the rows that stopped this subject, and only inside the window.
	 *
	 * @return void
	 */
	public function test_strikes_counts_the_stopped_rows_of_one_subject(): void {
		$ledger = new StrikeLedger( new SystemClock(), \wp_salt( 'antispam' ) );

		$mine   = Subject::fromIp( IpAddress::fromString( '203.0.113.9' ) );
		$theirs = Subject::fromIp( IpAddress::fromString( '203.0.113.10' ) );

		$this->log()->record( $this->blocked(), 'comment', $mine );
		$this->log()->record( $this->blocked(), 'comment', $mine );
		$this->log()->record( $this->blocked(), 'comment', $theirs );
		$this->log()->record( $this->allowed(), 'comment', $mine );

		self::assertSame( 2, $ledger->strikes( $mine, 30 * \DAY_IN_SECONDS ), 'the ledger counted another subject or an allowed row' );
		self::assertSame( 1, $ledger->strikes( $theirs, 30 * \DAY_IN_SECONDS ) );
		self::assertSame( 2, $ledger->strikes( $mine, 31 * \DAY_IN_SECONDS ) );
	}

	/**
	 * Two strikes raise a review signal, four block outright.
	 *
	 * @return void
	 */
	public function test_repeat_offender_escalates_with_the_strike_count(): void {
		$ledger   = new StrikeLedger( new SystemClock(), \wp_salt( 'antispam' ) );
		$detector = new RepeatOffenderDetector( $ledger );
		$subject  = Subject::fromEmail( \AntiSpam\Core\Domain\EmailAddress::fromString( 'repeat@example.test' ) );

		$submission = SubmissionBuilder::comment( 'a perfectly ordinary comment' )
			->withEmail( 'repeat@example.test' )
			->build();
		$context    = SubmissionBuilder::context();

		self::assertSame( Reason::NotSuppressed, $detector->inspect( $submission, $context )->reason(), 'one strike was enough' );

		$this->log()->record( $this->blocked(), 'comment', $subject );
		$this->log()->record( $this->blocked(), 'comment', $subject );

		$review = $detector->inspect( $submission, $context );
		self::assertSame( Reason::RepeatOffender, $review->reason() );
		self::assertSame( RepeatOffenderDetector::WEIGHT_REVIEW, $review->weight() );
		self::assertSame( '2', $review->evidence()['strikes'] ?? '' );

		$this->log()->record( $this->blocked(), 'comment', $subject );
		$this->log()->record( $this->blocked(), 'comment', $subject );

		$block = $detector->inspect( $submission, $context );
		self::assertSame( RepeatOffenderDetector::WEIGHT_BLOCK, $block->weight(), 'four strikes still only raised review' );
	}

	/**
	 * The body fingerprint of a stopped row is what the campaign detector matches on.
	 *
	 * @return void
	 */
	public function test_campaign_hash_matches_a_body_this_site_already_stopped(): void {
		$ledger   = new StrikeLedger( new SystemClock(), \wp_salt( 'antispam' ) );
		$detector = new CampaignHashDetector( $ledger );
		$text     = 'Buy cheap pills at http://spam.example/9 and tell every friend';
		$context  = SubmissionBuilder::context();

		$fresh = SubmissionBuilder::comment( $text )->build();
		self::assertSame( Reason::NotSuppressed, $detector->inspect( $fresh, $context )->reason(), 'a body never seen before matched' );

		$this->log()->record( $this->blocked(), 'comment', Subject::fromIp( IpAddress::fromString( '203.0.113.11' ) ), ContentFingerprint::of( $text ) );

		$again = $detector->inspect( $fresh, $context );
		self::assertSame( Reason::CampaignHash, $again->reason() );
		self::assertSame( CampaignHashDetector::WEIGHT, $again->weight() );
		self::assertSame( '1', $again->evidence()['repeats'] ?? '' );

		$other = SubmissionBuilder::comment( 'A completely different paragraph about caching' )->build();
		self::assertSame( Reason::NotSuppressed, $detector->inspect( $other, $context )->reason(), 'a different body matched' );
	}

	/**
	 * A missing table answers zero: the paid detectors fail open, never closed (ADR-010).
	 *
	 * @return void
	 */
	public function test_a_missing_table_answers_zero(): void {
		global $wpdb;

		$ledger  = new StrikeLedger( new SystemClock(), \wp_salt( 'antispam' ) );
		$subject = Subject::fromIp( IpAddress::fromString( '203.0.113.12' ) );

		$this->log()->record( $this->blocked(), 'comment', $subject );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- plugin-owned table name.
		$wpdb->query( 'DROP TABLE IF EXISTS ' . \AntiSpam\Platform\WordPress\Migration\MigrationRunner::table( 'decisions' ) );

		// The database error WordPress prints for a missing table is the point of the assertion, not a
		// failure: it is silenced so the run stays clean.
		$suppressed = $wpdb->suppress_errors( true );

		$strikes = $ledger->strikes( $subject, 30 * \DAY_IN_SECONDS );
		$repeats = $ledger->repeats( ContentFingerprint::of( 'anything at all' ), 90 * \DAY_IN_SECONDS );

		$wpdb->suppress_errors( $suppressed );

		self::assertSame( 0, $strikes, 'a missing decisions table was not fail-open' );
		self::assertSame( 0, $repeats, 'a missing decisions table was not fail-open' );
	}

	/**
	 * The adapter that writes the rows under test.
	 *
	 * @return WpDecisionLog
	 */
	private function log(): WpDecisionLog {
		return new WpDecisionLog( new SystemClock(), \wp_salt( 'antispam' ) );
	}

	/**
	 * A blocking decision.
	 *
	 * @return Decision
	 */
	private function blocked(): Decision {
		return Decision::of(
			Action::Block,
			Score::zero()->add( new Detection( DetectorKey::fromString( 'test.flagged' ), 90, Reason::RateLimited, array() ) )
		);
	}

	/**
	 * An allowing decision — the ledger must not count it as a strike.
	 *
	 * @return Decision
	 */
	private function allowed(): Decision {
		return Decision::of( Action::Allow, Score::zero() );
	}
}
