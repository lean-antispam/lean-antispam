<?php
/**
 * P7.3 — the scan reads history and changes nothing, even for a moderator (ADR-097 + ADR-098).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\ScanBatch;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\HistoryScanner;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemoryHistorySource;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * The scanner is the free half of the feature, so its two promises are the ones worth pinning:
 * it never trusts the caller's moderator flag, and it never writes.
 */
final class HistoryScannerTest extends TestCase {

	/**
	 * A pipeline that records what it was asked and answers with a fixed action.
	 *
	 * @param Action $action Answer for every row.
	 * @return PipelineInterface
	 */
	private function pipeline( Action $action ): PipelineInterface {
		return new class( $action ) implements PipelineInterface {

			/**
			 * Contexts seen, in call order.
			 *
			 * @var list<Context>
			 */
			public array $contexts = array();

			/**
			 * Answer for every row.
			 *
			 * @param Action $answer Fixed action.
			 */
			public function __construct( private readonly Action $answer ) {
			}

			/**
			 * Records the context and answers.
			 *
			 * @param Submission $submission Row.
			 * @param Context    $context Ambient facts.
			 * @return Decision
			 */
			public function process( Submission $submission, Context $context ): Decision {
				$this->contexts[] = $context;

				return Decision::of( $this->answer, Score::zero() );
			}

			/**
			 * No detectors: this double is about the wiring, not the scoring.
			 *
			 * @return list<\AntiSpam\Core\Domain\DetectorKey>
			 */
			public function detectorKeys(): array {
				return array();
			}
		};
	}

	/**
	 * Moderator-run history must still be scored as hostile.
	 *
	 * Without this the scan reports "nothing found" on the one site that installed the plugin — the
	 * admin's own comment passes `Pipeline` with `trusted_user` and the action arrives as `allow`.
	 *
	 * @return void
	 */
	public function test_the_trusted_flag_is_cleared_before_scoring(): void {
		$recorder = new class() implements PipelineInterface {

			/**
			 * Contexts seen, in call order.
			 *
			 * @var list<Context>
			 */
			public array $contexts = array();

			/**
			 * Records the context and always blocks.
			 *
			 * @param Submission $submission Row.
			 * @param Context    $context Ambient facts.
			 * @return Decision
			 */
			public function process( Submission $submission, Context $context ): Decision {
				$this->contexts[] = $context;

				return Decision::of( Action::Block, Score::zero() );
			}

			/**
			 * No detectors: this double is about the wiring, not the scoring.
			 *
			 * @return list<\AntiSpam\Core\Domain\DetectorKey>
			 */
			public function detectorKeys(): array {
				return array();
			}
		};

		$scanner = new HistoryScanner( $recorder );

		$batch = $scanner->scan( $this->source( 3 ), HistoryKind::Comment, null, 10, $this->context( true ) );

		self::assertSame( 3, $batch->scanned() );
		self::assertCount( 3, $recorder->contexts );

		foreach ( $recorder->contexts as $context ) {
			self::assertFalse( $context->canModerate() );
		}

		self::assertCount( 3, $batch->blocking() );
	}

	/**
	 * The scan is a read: the source is asked once and its rows are untouched.
	 *
	 * @return void
	 */
	public function test_the_scan_writes_nothing(): void {
		$source  = $this->source( 5 );
		$scanner = new HistoryScanner( $this->pipeline( Action::Allow ) );

		$first  = $scanner->scan( $source, HistoryKind::Comment, null, 10, $this->context( false ) );
		$second = $scanner->scan( $source, HistoryKind::Comment, null, 10, $this->context( false ) );

		self::assertEquals( $first->scanned(), $second->scanned() );
		self::assertSame( 5, $second->scanned() );
		self::assertSame( array(), $second->blocking() );
	}

	/**
	 * Three hundred rows are three hundred candidates — the batch never silently drops any.
	 *
	 * @return void
	 */
	public function test_every_row_becomes_a_candidate(): void {
		$batch = ( new HistoryScanner( $this->pipeline( Action::Review ) ) )
			->scan( $this->source( 300 ), HistoryKind::Comment, null, 300, $this->context( false ) );

		self::assertSame( 300, $batch->scanned() );
		self::assertSame( array( 'review' => 300 ), $batch->counts() );
	}

	/**
	 * The cursor is the last identifier read, and the last page says so with a null cursor.
	 *
	 * @return void
	 */
	public function test_the_cursor_walks_the_history_once(): void {
		$scanner = new HistoryScanner( $this->pipeline( Action::Allow ) );
		$source  = $this->source( 250 );
		$after   = null;
		$seen    = 0;
		$steps   = 0;

		do {
			$batch = $scanner->scan( $source, HistoryKind::Comment, $after, 100, $this->context( false ) );
			$seen += $batch->scanned();
			$after = $batch->nextAfter();
			++$steps;
		} while ( ! $batch->isLast() && $steps < 10 );

		self::assertSame( 3, $steps );
		self::assertSame( 250, $seen );
	}

	/**
	 * A limit of zero or less is a programming error, not an empty scan.
	 *
	 * @return void
	 */
	public function test_a_non_positive_limit_is_rejected(): void {
		$this->expectException( InvalidArgumentException::class );

		( new HistoryScanner( $this->pipeline( Action::Allow ) ) )
			->scan( $this->source( 1 ), HistoryKind::Comment, null, 0, $this->context( false ) );
	}

	/**
	 * A row without a usable identifier cannot be acted on later, so it is not a candidate.
	 *
	 * @return void
	 */
	public function test_rows_without_an_identifier_are_dropped(): void {
		$source = new InMemoryHistorySource(
			array( HistoryKind::Comment->value => array( $this->submission( 0 ), $this->submission( 7 ) ) )
		);

		$batch = ( new HistoryScanner( $this->pipeline( Action::Block ) ) )
			->scan( $source, HistoryKind::Comment, null, 10, $this->context( false ) );

		self::assertSame( 1, $batch->scanned() );
		self::assertSame( 7, $batch->candidates()[0]->objectId() );
	}

	/**
	 * A source of N comments.
	 *
	 * @param int $rows Rows.
	 * @return InMemoryHistorySource
	 */
	private function source( int $rows ): InMemoryHistorySource {
		$submissions = array();

		for ( $id = 1; $id <= $rows; $id++ ) {
			$submissions[] = $this->submission( $id );
		}

		return new InMemoryHistorySource( array( HistoryKind::Comment->value => $submissions ) );
	}

	/**
	 * One comment-shaped submission.
	 *
	 * @param int $id Identifier.
	 * @return Submission
	 */
	private function submission( int $id ): Submission {
		return new Submission(
			SubmissionId::fromString( (string) $id ),
			SubmissionKind::Comment,
			null,
			null,
			UserAgent::fromString( null ),
			Content::fromString( 'existing comment ' . $id ),
			array( 'history' => HistoryKind::Comment->value ),
			new DateTimeImmutable( '2026-01-01 00:00:00' )
		);
	}

	/**
	 * Ambient facts as an adapter would build them.
	 *
	 * @param bool $canModerate What the caller claims.
	 * @return Context
	 */
	private function context( bool $canModerate ): Context {
		return new Context( 'site-hash', $canModerate, 'uk', 'scan-test', new FrozenClock() );
	}
}
