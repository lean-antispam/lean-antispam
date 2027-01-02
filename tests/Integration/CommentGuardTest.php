<?php
/**
 * T6.18–T6.20: the comment guard on a real WordPress — the one path a site owner sees, driven through
 * `wp_new_comment()` so `pre_comment_approved`, the settings, the datasets and the tables are the real
 * ones.
 *
 * The unit suite proves the decision logic with fakes; what it cannot prove is that a benign comment
 * still gets published. That is the failure a rate-limit bug produced once already (ADR-056): spam
 * blocked, and everything else blocked with it, while every test stayed green.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\FailMode;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Engine\DecisionPolicy;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Core\Engine\ReputationPipeline;
use AntiSpam\Core\Support\Result;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\CommentGuard;
use AntiSpam\Tests\Support\CountingReputationProvider;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\RecordingEventDispatcher;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Shared\SystemClock;

/**
 * Comments through the real filters and tables.
 */
final class CommentGuardTest extends WordPressTestCase {

	/**
	 * Spam that clears the default block threshold: a disposable domain plus spam wording.
	 *
	 * @var string
	 */
	private const SPAM_TEXT = 'Buy cheap viagra casino online payday loan http://spam-one.example http://spam-two.example http://spam-three.example';

	/**
	 * Schema per test: the base class throws the plugin's tables away between tests on purpose.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		Installer::activate();

		// These tests measure the plugin, not WordPress. Core answers first on its own terms —
		// "author must have a previously approved comment", the 15-second flood interval, the link
		// limit — and any of those turns the result into '0' or a WP_Error for reasons this suite
		// cannot see. With them off, 'spam' and '1' are the plugin's verdict only.
		\update_option( 'comment_moderation', 0 );
		\update_option( 'comment_previously_approved', 0 );
		\update_option( 'comment_max_links', 0 );
		\add_filter( 'wp_is_comment_flood', '__return_false' );
	}

	/**
	 * Stores a comment the way WordPress would and returns the status it ended up with.
	 *
	 * @param string $email   Author email.
	 * @param string $content Comment body.
	 * @return string `comment_approved`: '1', '0', 'spam', 'trash'.
	 */
	private function submit( string $email, string $content ): string {
		$post_id = self::factory()->post->create(
			array(
				'post_title'     => 'A post that accepts comments',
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
				'comment_author_IP'    => '203.0.113.77',
				'comment_agent'        => 'Mozilla/5.0',
				'comment_type'         => 'comment',
				'comment_parent'       => 0,
				'user_id'              => 0,
			),
			true
		);

		self::assertIsInt( $comment_id, 'the comment was not stored: ' . ( \is_wp_error( $comment_id ) ? $comment_id->get_error_message() : 'unknown reason' ) );

		$comment = \get_comment( $comment_id );

		self::assertNotNull( $comment );

		return $comment->comment_approved;
	}

	/**
	 * Rows in the decisions table, as `action` => count.
	 *
	 * @return array<string,int>
	 */
	private function decisions_by_action(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT action, COUNT(*) AS total FROM %i GROUP BY action', MigrationRunner::table( 'decisions' ) ),
			ARRAY_A
		);

		$counts = array();

		foreach ( (array) $rows as $row ) {
			$counts[ (string) $row['action'] ] = (int) $row['total'];
		}

		return $counts;
	}

	/**
	 * A benign comment is published — the guard must not be a wall (T6.18).
	 *
	 * @return void
	 */
	public function test_a_clean_comment_is_approved(): void {
		$status = $this->submit( 'reader@example.com', 'Thanks for the write-up, the schema section helped me a lot.' );

		self::assertSame( '1', $status, 'a benign comment was not approved' );
		self::assertSame( array(), $this->decisions_by_action(), 'a benign comment was recorded as a decision' );
	}

	/**
	 * Spam wording from a disposable domain is filed as spam and recorded (T6.19).
	 *
	 * @return void
	 */
	public function test_a_disposable_domain_with_spam_wording_is_filed_as_spam(): void {
		$status = $this->submit( 'smoke@mailinator.com', self::SPAM_TEXT . ' first' );

		self::assertSame( 'spam', $status, 'a spam comment was not filed as spam' );
		self::assertSame( array( 'block' => 1 ), $this->decisions_by_action(), 'the blocked comment was not recorded in the decisions table' );
	}

	/**
	 * A suppressed address gets through with the same spam payload (T6.20).
	 *
	 * The allow path is worth its own test: it is the escape hatch support tells customers to use, and
	 * it runs before scoring — one broken lookup there and a suppressed customer stays blocked.
	 *
	 * @return void
	 */
	public function test_a_suppressed_address_is_let_through(): void {
		$clock = new SystemClock();
		$store = new WpSuppressionStore( $clock, \wp_salt( 'antispam' ) );
		$email = EmailAddress::fromString( 'smoke@mailinator.com' );
		$store->suppress(
			Subject::fromEmail( $email ),
			new Context( 'integration', false, 'en_US', 'req-' . \substr( \hash( 'sha256', 'suppress' ), 0, 8 ), $clock ),
			Reason::Suppressed
		);

		$status = $this->submit( 'smoke@mailinator.com', self::SPAM_TEXT . ' second' );

		self::assertSame( '1', $status, 'a suppressed address was still blocked' );
		self::assertSame( array(), $this->decisions_by_action(), 'the allow path still recorded a decision' );
	}

	/**
	 * A degraded verdict is the one case where an `allow` earns a row in the log: the admin screen's
	 * "skipped to the fallback plan" counter reads exactly these rows (ADR-270).
	 *
	 * @return void
	 */
	public function test_a_degraded_allow_is_recorded_with_its_reason(): void {
		global $wpdb;

		$status = $this->degraded_guard( FailMode::FailOpen )->filter(
			'1',
			array(
				'comment_content'      => 'A perfectly ordinary comment the upstream could not judge.',
				'comment_author_email' => 'reader@example.com',
			)
		);

		self::assertSame( '1', $status, 'fail-open must not hold the comment' );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin-owned table name, no user input in the query; this suite reads the rows back.
		$rows = $wpdb->get_results( 'SELECT action, reasons, subject_hash, content_hash FROM ' . MigrationRunner::table( 'decisions' ), ARRAY_A );

		self::assertCount( 1, (array) $rows, 'a degraded allow was not recorded' );
		self::assertSame( 'allow', $rows[0]['action'] );
		self::assertStringContainsString( 'provider_degraded', (string) $rows[0]['reasons'] );
		self::assertNotSame( '', (string) $rows[0]['content_hash'], 'the fingerprint travels with the row' );
		self::assertStringNotContainsString( 'reader@example.com', (string) $rows[0]['subject_hash'], 'the row stores a hash, not an address' );
	}

	/**
	 * Under fail-closed the same outage holds the submission for moderation.
	 *
	 * @return void
	 */
	public function test_a_degraded_verdict_holds_under_fail_closed(): void {
		$status = $this->degraded_guard( FailMode::FailClosed )->filter(
			'1',
			array(
				'comment_content'      => 'Another ordinary comment, same failing upstream.',
				'comment_author_email' => 'reader2@example.com',
			)
		);

		self::assertSame( 0, $status, 'fail-closed must hold the comment for moderation' );
	}

	/**
	 * A comment guard whose upstream always fails: the local score reaches review, the lookup fails,
	 * and the configured fail mode decides — the real `ReputationPipeline` and the real table.
	 *
	 * @param FailMode $failMode Degradation policy.
	 * @return CommentGuard
	 */
	private function degraded_guard( FailMode $failMode ): CommentGuard {
		$scoring  = Pipeline::withDetectors(
			array( new FixedDetector( DetectorKey::fromString( 'test.signal' ), 50 ) )
		);
		$pipeline = new ReputationPipeline(
			$scoring,
			new CountingReputationProvider( Result::err( new Failure( 'reputation.timeout' ) ) ),
			DecisionPolicy::defaults(),
			$failMode
		);

		return new CommentGuard(
			$pipeline,
			new WpRequestFactory( new SystemClock() ),
			new WpTranslator(),
			new RecordingEventDispatcher(),
			null,
			new WpDecisionLog( new SystemClock(), \wp_salt( 'antispam' ) )
		);
	}
}
