<?php
/**
 * Tests for the WordPress guards (docs/TESTING.md T2, T8.1).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Engine\AutoApproval;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Platform\WordPress\Adapter\WpAuthorHistory;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\CommentGuard;
use AntiSpam\Platform\WordPress\Hook\ContactForm7Guard;
use AntiSpam\Platform\WordPress\Hook\RegistrationGuard;
use AntiSpam\Platform\WordPress\Hook\WooCheckoutGuard;
use AntiSpam\Tests\Support\FixedDetector;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\NoticeCollector;
use AntiSpam\Tests\Support\RecordingEventDispatcher;
use AntiSpam\Tests\Support\WordPressTestCase;
use AntiSpam\Tests\Support\FakeWpdb;
use Brain\Monkey\Actions;
use Brain\Monkey\Functions;
use WP_Error;

/**
 * Each guard maps a Core decision onto the platform's own rejection mechanism.
 */
final class WordPressGuardsTest extends WordPressTestCase {

	/**
	 * Human comments pass through unchanged.
	 *
	 * @return void
	 */
	public function test_comment_guard_allows_clean_comment(): void {
		$guard = $this->commentGuard( 0 );

		self::assertSame( '1', $guard->filter( '1', array( 'comment_content' => 'nice article' ) ) );
	}

	/**
	 * Blocked comments become spam, review-level ones become pending.
	 *
	 * @return void
	 */
	public function test_comment_guard_blocks_and_holds(): void {
		self::assertSame( 'spam', $this->commentGuard( 90 )->filter( '1', array( 'comment_content' => 'spam' ) ) );
		self::assertSame( 0, $this->commentGuard( 55 )->filter( '1', array( 'comment_content' => 'maybe spam' ) ) );
	}

	/**
	 * A decision event is emitted without PII.
	 *
	 * @return void
	 */
	public function test_comment_guard_emits_pii_free_event(): void {
		$events = new RecordingEventDispatcher();
		$guard  = new CommentGuard( $this->pipeline( 90 ), new WpRequestFactory( new FrozenClock() ), new WpTranslator(), $events );

		$guard->filter(
			'1',
			array(
				'comment_content'      => 'spam text',
				'comment_author_email' => 'bot@example.com',
			)
		);

		self::assertSame( array( 'decision.made' ), $events->names() );
		self::assertArrayNotHasKey( 'email', $events->events[0][1] );
		self::assertSame( 'block', $events->events[0][1]['action'] );
	}

	/**
	 * Registrations are vetoed with a translated error.
	 *
	 * @return void
	 */
	public function test_registration_guard_vetoes(): void {
		$guard  = new RegistrationGuard( $this->pipeline( 90 ), new WpRequestFactory( new FrozenClock() ), new WpTranslator(), new RecordingEventDispatcher() );
		$errors = $guard->filter( new WP_Error(), 'bot', 'bot@mailinator.com' );

		self::assertTrue( $errors->has_errors() );
		self::assertContains( 'antispam_blocked', $errors->get_error_codes() );
	}

	/**
	 * Clean registrations are untouched.
	 *
	 * @return void
	 */
	public function test_registration_guard_allows_clean(): void {
		$guard  = new RegistrationGuard( $this->pipeline( 0 ), new WpRequestFactory( new FrozenClock() ), new WpTranslator(), new RecordingEventDispatcher() );
		$errors = $guard->filter( new WP_Error(), 'human', 'human@example.com' );

		self::assertFalse( $errors->has_errors() );
	}

	/**
	 * WooCommerce checkout gets an error notice, never a thrown exception.
	 *
	 * @return void
	 */
	public function test_woo_guard_adds_notice(): void {
		NoticeCollector::reset();
		$guard = new WooCheckoutGuard( $this->pipeline( 90 ), new WpRequestFactory( new FrozenClock() ), new WpTranslator(), new RecordingEventDispatcher() );

		$guard->validate(
			array(
				'billing_email'  => 'bot@example.com',
				'order_comments' => 'spam',
			)
		);

		self::assertCount( 1, NoticeCollector::$notices );
		self::assertSame( 'error', NoticeCollector::$notices[0][1] );

		NoticeCollector::reset();

		( new WooCheckoutGuard( $this->pipeline( 0 ), new WpRequestFactory( new FrozenClock() ), new WpTranslator(), new RecordingEventDispatcher() ) )
			->validate( array( 'billing_email' => 'human@example.com' ) );

		self::assertCount( 0, NoticeCollector::$notices );
	}

	/**
	 * Contact Form 7 spam flag is respected in both directions.
	 *
	 * @return void
	 */
	public function test_cf7_guard_sets_spam_flag(): void {
		$submission = new class() {
			/**
			 * Posted data.
			 *
			 * @return array<string,string>
			 */
			public function get_posted_data(): array {
				return array(
					'your-email'   => 'bot@example.com',
					'your-message' => 'cheap viagra http://a.example http://b.example http://c.example',
				);
			}
		};

		$blocking = new ContactForm7Guard( $this->pipeline( 90 ), new WpRequestFactory( new FrozenClock() ), new WpTranslator(), new RecordingEventDispatcher() );
		$allowing = new ContactForm7Guard( $this->pipeline( 0 ), new WpRequestFactory( new FrozenClock() ), new WpTranslator(), new RecordingEventDispatcher() );

		self::assertTrue( $blocking->filter( false, $submission ) );
		self::assertFalse( $allowing->filter( false, $submission ) );
		self::assertTrue( $allowing->filter( true, $submission ), 'An already-spam submission stays spam.' );
	}

	/**
	 * Pingbacks and trackbacks arrive as comments, so the same filter decides them (readme promise).
	 *
	 * @return void
	 */
	public function test_comment_guard_covers_pingbacks_and_trackbacks(): void {
		foreach ( array( 'pingback', 'trackback' ) as $type ) {
			$data = array(
				'comment_type'    => $type,
				'comment_content' => 'https://spam.example/links-back',
			);

			self::assertSame(
				'spam',
				$this->commentGuard( 90 )->filter( '1', $data ),
				$type . ' is scored by the comment filter and can become spam'
			);
			self::assertSame(
				'1',
				$this->commentGuard( 0 )->filter( '1', $data ),
				'a clean ' . $type . ' keeps its approval state'
			);
		}
	}

	/**
	 * The second `pre_comment_approved` call for the same submission reuses the first decision
	 * (ADR-057): one lookup, one limiter statement, one log row per submission.
	 *
	 * @return void
	 */
	public function test_comment_guard_scores_a_submission_once_per_request(): void {
		$pipeline = $this->createMock( PipelineInterface::class );
		$pipeline->expects( self::once() )
			->method( 'process' )
			->willReturn( Decision::of( Action::Review, Score::zero() ) );

		$guard = new CommentGuard( $pipeline, new WpRequestFactory( new FrozenClock() ), new WpTranslator(), new RecordingEventDispatcher() );
		$data  = array( 'comment_content' => 'maybe spam' );

		self::assertSame( 0, $guard->filter( '1', $data ) );
		self::assertSame( 0, $guard->filter( '1', $data ), 'the retry after a failed insert is the same submission' );
	}

	/**
	 * Guards register the documented hooks.
	 *
	 * @return void
	 */
	public function test_guards_register_their_hooks(): void {
		$requests = new WpRequestFactory( new FrozenClock() );

		Actions\expectAdded( 'woocommerce_after_checkout_validation' )->once();
		( new WooCheckoutGuard( $this->pipeline( 0 ), $requests, new WpTranslator(), new RecordingEventDispatcher() ) )->register();

		\Brain\Monkey\Filters\expectAdded( 'registration_errors' )->once();
		( new RegistrationGuard( $this->pipeline( 0 ), $requests, new WpTranslator(), new RecordingEventDispatcher() ) )->register();

		\Brain\Monkey\Filters\expectAdded( 'wpcf7_spam' )->once();
		( new ContactForm7Guard( $this->pipeline( 0 ), $requests, new WpTranslator(), new RecordingEventDispatcher() ) )->register();

		self::assertTrue( true, 'All three guards registered their hooks.' );
	}

	/**
	 * Builds a comment guard with one detector of the given weight.
	 *
	 * @param int $weight Detector weight.
	 * @return CommentGuard
	 */
	private function commentGuard( int $weight ): CommentGuard {
		return new CommentGuard( $this->pipeline( $weight ), new WpRequestFactory( new FrozenClock() ), new WpTranslator(), new RecordingEventDispatcher() );
	}

	/**
	 * An author the site already approved twice is published without a moderator (ADR-244), and the
	 * comment carries the flag the add-on's column reads.
	 *
	 * @return void
	 */
	public function test_comment_guard_publishes_a_known_author(): void {
		$wpdb          = new FakeWpdb();
		$wpdb->nextVar = '2';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fake database is how a unit test drives the query.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fake database is how a unit test drives the query.
		$GLOBALS['wpdb'] = $wpdb;
		$written         = array();
		Functions\when( 'add_comment_meta' )->alias(
			static function ( int $id, string $key ) use ( &$written ): bool {
				$written[ $key ] = $id;

				return true;
			}
		);

		$guard = $this->autoGuard( new AutoApproval() );
		$data  = array(
			'comment_content'      => 'nice article',
			'comment_author_email' => 'known@example.com',
		);

		self::assertSame( '1', $guard->filter( 0, $data ), 'a held comment is published' );

		$guard->remember( 42 );

		self::assertSame( array( CommentGuard::META => 42 ), $written );

		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * One approval short, or dry run, leaves the comment in the queue.
	 *
	 * @return void
	 */
	public function test_comment_guard_leaves_unproven_authors_alone(): void {
		$data = array(
			'comment_content'      => 'nice article',
			'comment_author_email' => 'newcomer@example.com',
		);

		$wpdb          = new FakeWpdb();
		$wpdb->nextVar = '1';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fake database is how a unit test drives the query.
		$GLOBALS['wpdb'] = $wpdb;

		self::assertSame( 0, $this->autoGuard( new AutoApproval() )->filter( 0, $data ), 'one approval is not history' );

		$wpdb->nextVar = '5';

		self::assertSame( 0, $this->autoGuard( new AutoApproval( true ) )->filter( 0, $data ), 'dry run never publishes' );

		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * A comment WordPress already refused (duplicate, blocked address) is not ours to approve.
	 *
	 * @return void
	 */
	public function test_comment_guard_does_not_override_a_refusal(): void {
		$wpdb          = new FakeWpdb();
		$wpdb->nextVar = '9';
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- a fake database is how a unit test drives the query.
		$GLOBALS['wpdb'] = $wpdb;

		$guard = $this->autoGuard( new AutoApproval() );
		$data  = array(
			'comment_content'      => 'nice article',
			'comment_author_email' => 'known@example.com',
		);

		self::assertSame( 'spam', $guard->filter( 'spam', $data ) );
		self::assertSame( '1', $guard->filter( '1', $data ), 'an already approved comment keeps its state' );

		unset( $GLOBALS['wpdb'] );
	}

	/**
	 * Comment guard with the approval rule wired and no detector at all.
	 *
	 * @param AutoApproval $rule Rule.
	 * @return CommentGuard
	 */
	private function autoGuard( AutoApproval $rule ): CommentGuard {
		return new CommentGuard(
			Pipeline::withDetectors( array() ),
			new WpRequestFactory( new FrozenClock() ),
			new WpTranslator(),
			new RecordingEventDispatcher(),
			null,
			null,
			null,
			$rule,
			new WpAuthorHistory()
		);
	}

	/**
	 * Pipeline with a single fixed detector.
	 *
	 * @param int $weight Detector weight.
	 * @return PipelineInterface
	 */
	private function pipeline( int $weight ): PipelineInterface {
		return Pipeline::withDetectors( array( new FixedDetector( DetectorKey::fromString( 'test.fixed' ), $weight, Reason::Honeypot ) ) );
	}
}
