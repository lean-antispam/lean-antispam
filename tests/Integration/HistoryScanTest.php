<?php
/**
 * P7.3 against a real WordPress and a real MySQL: the scan reads history and writes nothing.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Engine\HistoryScanner;
use AntiSpam\Core\Engine\Pipeline;
use AntiSpam\Platform\WordPress\Adapter\WpHistorySource;
use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
use AntiSpam\Platform\WordPress\Adapter\WpScanCandidateStore;
use AntiSpam\Platform\WordPress\Adapter\WpScanSession;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Admin\HistoryScanPage;
use AntiSpam\Platform\WordPress\Admin\ScanHandler;
use AntiSpam\Platform\WordPress\Installer;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\FixedDetector;
use WPDieException;

/**
 * The one promise that matters: a scan over three hundred real comments leaves every status alone, and
 * the review list it produces is the plugin's own table — not a comment, not a user, not a post.
 */
final class HistoryScanTest extends WordPressTestCase {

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
	 * Scanning 300 comments changes none of them.
	 *
	 * @return void
	 */
	public function test_scanning_three_hundred_comments_changes_nothing(): void {
		for ( $index = 0; $index < 300; $index++ ) {
			$this->comment( 'legitimate comment ' . $index );
		}

		$before  = $this->statuses();
		$scanner = $this->scanner( array( new FixedDetector( DetectorKey::fromString( 'test.always' ), 100 ) ) );
		$context = $this->context();
		$after   = null;
		$seen    = 0;
		$steps   = 0;

		do {
			$batch = $scanner->scan( new WpHistorySource(), HistoryKind::Comment, $after, 100, $context );
			$seen += $batch->scanned();
			$after = $batch->nextAfter();
			++$steps;
		} while ( ! $batch->isLast() && $steps < 10 );

		self::assertGreaterThanOrEqual( 300, $seen, 'the scan did not reach every comment' );
		// Keyset paging cannot know the table ends on a full page, so a size that is an exact multiple
		// of the batch costs one final empty request. That is cheaper than counting the table, and it
		// is the only "wasted" step allowed here.
		self::assertLessThanOrEqual( (int) \ceil( $seen / 100 ) + 1, $steps, 'the scan asked for more pages than the rows justify' );
		self::assertSame( $before, $this->statuses(), 'the scan changed a comment status' );
	}

	/**
	 * Only `block` rows are offered for cleanup; a clean history yields none.
	 *
	 * @return void
	 */
	public function test_only_blocking_rows_are_candidates(): void {
		for ( $index = 0; $index < 10; $index++ ) {
			$this->comment( 'comment ' . $index );
		}

		$quiet = $this->scanner()->scan( new WpHistorySource(), HistoryKind::Comment, null, 100, $this->context() );

		self::assertSame( 10, $quiet->scanned() );
		self::assertSame( array(), $quiet->blocking(), 'no detectors, no block' );

		$loud = $this->scanner( array( new FixedDetector( DetectorKey::fromString( 'test.always' ), 100 ) ) )
			->scan( new WpHistorySource(), HistoryKind::Comment, null, 100, $this->context() );

		self::assertCount( 10, $loud->blocking() );

		foreach ( $loud->blocking() as $candidate ) {
			self::assertTrue( $candidate->isBlocking() );
		}
	}

	/**
	 * The free half persists its candidates and nothing else.
	 *
	 * @return void
	 */
	public function test_the_session_keeps_the_candidates_it_scanned(): void {
		for ( $index = 0; $index < 3; $index++ ) {
			$this->comment( 'comment ' . (string) $index );
		}

		$clock   = new SystemClock();
		$store   = new WpScanCandidateStore( $clock );
		$session = new WpScanSession( new WpHistorySource(), $this->scanner(), $store, $clock );
		$before  = $this->statuses();

		$session->start( HistoryKind::Comment );
		$batch = $session->next( $this->context() );
		$state = $session->state();

		self::assertSame( 3, $batch->scanned() );
		self::assertSame( 3, $state['scanned'] );
		self::assertTrue( $state['finished'], 'three rows are one (short) page, so the scan is done' );

		$rows = $store->rows( $state['scan_id'] );

		self::assertSame( array(), $rows, 'a row the cleanup can never act on must not sit in the review list' );

		$summary = $store->summary( $state['scan_id'] );

		self::assertSame( 3, $summary['total'] );
		self::assertSame( 3, $summary['actions']['allow'] ?? 0, 'no detectors means every row is allowed, and the totals say so' );
		self::assertSame( 0, $summary['actionable'], 'an allowed row is never waiting for a decision' );

		self::assertSame( $before, $this->statuses(), 'persisting candidates must not touch comments' );
	}

	/**
	 * The review list is the cleanup queue: only `block` rows still pending appear, and a row an
	 * action already handled leaves the list — the bug this pins is an `allow` (or already applied)
	 * row sitting on "Existing spam" forever, which reads as "the cleanup does not clean".
	 *
	 * @return void
	 */
	public function test_the_review_list_shows_only_rows_waiting_for_cleanup(): void {
		for ( $index = 0; $index < 3; $index++ ) {
			$this->comment( 'buy cheap pills ' . (string) $index );
		}

		$clock   = new SystemClock();
		$store   = new WpScanCandidateStore( $clock );
		$session = new WpScanSession(
			new WpHistorySource(),
			$this->scanner( array( new FixedDetector( DetectorKey::fromString( 'test.always' ), 100 ) ) ),
			$store,
			$clock
		);

		$session->start( HistoryKind::Comment );
		$session->next( $this->context() );

		$scanId = $session->state()['scan_id'];

		self::assertCount( 3, $store->rows( $scanId ), 'the blocking rows are not in the queue' );

		$ids = \array_map( static fn ( array $row ): int => (int) $row['object_id'], $store->rows( $scanId ) );

		$store->markApplied( $scanId, $ids, 0 );

		self::assertSame( array(), $store->rows( $scanId ), 'an applied row is still in the review list' );
		self::assertSame( 0, $store->summary( $scanId )['actionable'] );
	}

	/**
	 * "Start over" clears the review list and scans nothing.
	 *
	 * The bug this pins: the same POST used to reset the cursor *and* scan the first batch, so the
	 * table filled with the same rows again and the click looked ignored.
	 *
	 * @return void
	 */
	public function test_start_over_clears_the_review_list_and_scans_nothing(): void {
		for ( $index = 0; $index < 3; $index++ ) {
			$this->comment( 'comment ' . (string) $index );
		}

		$clock   = new SystemClock();
		$store   = new WpScanCandidateStore( $clock );
		$session = new WpScanSession(
			new WpHistorySource(),
			$this->scanner( array( new FixedDetector( DetectorKey::fromString( 'test.always' ), 100 ) ) ),
			$store,
			$clock
		);

		$session->start( HistoryKind::Comment );
		$session->next( $this->context() );

		$first = $session->state()['scan_id'];

		self::assertCount( 3, $store->rows( $first ) );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$post = array(
			ScanHandler::NONCE_FIELD => \wp_create_nonce( ScanHandler::NONCE ),
			'antispam_scan_kind'     => HistoryKind::Comment->value,
			'antispam_scan_mode'     => 'restart',
		);

		$_POST    = $post;
		$_REQUEST = $post;

		// The handler ends by redirecting; in PHPUnit `header()` would print "headers already sent".
		\add_filter( 'wp_redirect', '__return_false', 99 );

		try {
			( new ScanHandler( $session, new WpRequestReader(), new WpTranslator( 'lean-antispam' ) ) )->handle();
		} finally {
			\remove_filter( 'wp_redirect', '__return_false', 99 );

			$_POST    = array();
			$_REQUEST = array();
		}

		$state = $session->state();

		self::assertNotSame( $first, $state['scan_id'], 'the cursor was not reset' );
		self::assertSame( 0, $state['scanned'], 'the restart request scanned rows, so the table filled again' );
		self::assertSame( array(), $store->rows( $state['scan_id'] ), 'the table is not empty after Start over' );
		self::assertSame( array(), $store->rows( $first ), 'the rows of the pass before Start over are still stored' );
	}

	/**
	 * A scan with more rows than one page prints a pager, and page two shows the rest — the screen
	 * used to stop at the hundredth candidate with no way to see the others.
	 *
	 * @return void
	 */
	public function test_a_long_scan_is_paged(): void {
		for ( $index = 0; $index < 150; $index++ ) {
			$this->comment( 'comment ' . (string) $index );
		}

		$clock   = new SystemClock();
		$store   = new WpScanCandidateStore( $clock );
		$session = new WpScanSession(
			new WpHistorySource(),
			$this->scanner( array( new FixedDetector( DetectorKey::fromString( 'test.always' ), 100 ) ) ),
			$store,
			$clock
		);

		$session->start( HistoryKind::Comment );
		$session->next( $this->context() );
		$session->next( $this->context() );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$page = new HistoryScanPage( $session, $store, new WpHistorySource(), new WpTranslator( 'lean-antispam' ) );

		try {
			$_GET  = array();
			$first = $this->renderPage( $page );

			$_GET   = array( 'paged' => '2' );
			$second = $this->renderPage( $page );
		} finally {
			$_GET = array();
		}

		self::assertStringContainsString( 'Page 1 of 2', $first );
		self::assertStringContainsString( 'paged=2', $first );
		self::assertStringContainsString( 'Page 2 of 2', $second );
		self::assertStringContainsString( 'paged=1', $second );

		// One header row plus the rows of the page: 100 on the first, the remaining 50 on the second.
		self::assertSame( 100, \substr_count( $first, '<tr>' ) - 1, 'the first page is not one table page long' );
		self::assertSame( 50, \substr_count( $second, '<tr>' ) - 1, 'the second page did not carry the rest' );
	}

	/**
	 * The screen's markup, with output buffering closed even when rendering throws.
	 *
	 * @param HistoryScanPage $page Screen.
	 * @return string
	 */
	private function renderPage( HistoryScanPage $page ): string {
		\ob_start();

		try {
			$page->render();
		} finally {
			$html = (string) \ob_get_clean();
		}

		return $html;
	}

	/**
	 * A subscriber cannot run the scan, and the refusal writes nothing.
	 *
	 * @return void
	 */
	public function test_the_scan_handler_refuses_without_the_capability(): void {
		$this->comment( 'comment to scan' );

		\wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$clock   = new SystemClock();
		$store   = new WpScanCandidateStore( $clock );
		$session = new WpScanSession( new WpHistorySource(), $this->scanner(), $store, $clock );
		$handler = new ScanHandler( $session, new WpRequestReader(), new WpTranslator( 'lean-antispam' ) );

		$refused = false;

		try {
			$handler->handle();
		} catch ( \Exception $exception ) {
			// The WP test library turns `wp_die()` into WPDieException; naming it as a string keeps
			// PHPStan honest — the class only exists inside the test library, not in the stubs.
			$refused = 'WPDieException' === $exception::class;
		}

		self::assertTrue( $refused, 'the handler let a subscriber through' );
		self::assertSame( array(), $store->rows( $session->state()['scan_id'] ), 'a refused request must not write candidates' );
	}

	/**
	 * A scanner over the given detectors.
	 *
	 * @param array<int,\AntiSpam\Core\Contract\DetectorInterface> $detectors Detectors.
	 * @return HistoryScanner
	 */
	private function scanner( array $detectors = array() ): HistoryScanner {
		return new HistoryScanner( Pipeline::withDetectors( $detectors ) );
	}

	/**
	 * Ambient facts, as the adapter builds them.
	 *
	 * @return Context
	 */
	private function context(): Context {
		return new Context( 'site-hash', true, 'uk', 'history-scan-test', new SystemClock() );
	}

	/**
	 * One approved comment with a hostile-looking body.
	 *
	 * @param string $content Comment body.
	 * @return int Comment identifier.
	 */
	private function comment( string $content ): int {
		$post = self::factory()->post->create();

		$id = \wp_insert_comment(
			array(
				'comment_post_ID'      => $post,
				'comment_content'      => $content,
				'comment_approved'     => 1,
				'comment_author'       => 'Author',
				'comment_author_email' => 'author-' . \wp_generate_password( 6, false ) . '@example.com',
				'comment_author_IP'    => '203.0.113.10',
				'comment_date_gmt'     => \gmdate( 'Y-m-d H:i:s' ),
			)
		);

		return \is_int( $id ) ? $id : 0;
	}

	/**
	 * Every comment status, as a comparable snapshot.
	 *
	 * @return list<string>
	 */
	private function statuses(): array {
		global $wpdb;

		$rows = $wpdb->get_results( "SELECT comment_ID, comment_approved FROM {$wpdb->comments} ORDER BY comment_ID ASC", \ARRAY_A );

		return \array_map(
			static fn ( array $row ): string => (string) $row['comment_ID'] . ':' . (string) $row['comment_approved'],
			\is_array( $rows ) ? $rows : array()
		);
	}
}
