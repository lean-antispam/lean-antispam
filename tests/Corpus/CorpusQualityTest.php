<?php
/**
 * Golden-corpus quality gate: false positives on clean traffic, recall on spam (docs/TESTING.md T4).
 *
 * @package AntiSpam\Tests\Corpus
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Corpus;

use AntiSpam\Core\Detector\DisposableEmailDetector;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Detector\TorExitDetector;
use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Engine\DetectorRegistry;
use AntiSpam\Tests\Corpus\Support\CorpusGenerator;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use AntiSpam\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

/**
 * Budgets: false-positive rate ≤ 0.5 % on clean traffic, recall ≥ 95 % on spam.
 *
 * Refresh the committed metrics only after an intentional scoring change:
 * CORPUS_WRITE_SNAPSHOT=1 vendor/bin/phpunit --testsuite=corpus
 */
final class CorpusQualityTest extends TestCase {

	/**
	 * Corpus size (5 000+ as planned).
	 */
	private const CASES = 5000;

	/**
	 * Maximum share of clean submissions that are not allowed.
	 */
	private const MAX_FALSE_POSITIVE_RATE = 0.005;

	/**
	 * Minimum share of spam submissions that are flagged.
	 */
	private const MIN_RECALL = 0.95;

	/**
	 * Path of the committed metrics snapshot.
	 *
	 * @return string
	 */
	private function snapshotPath(): string {
		return __DIR__ . '/metrics.snapshot.json';
	}

	/**
	 * Measures the corpus and asserts the budgets.
	 *
	 * @return void
	 */
	public function test_quality_budgets(): void {
		$metrics = $this->measure();

		self::assertLessThanOrEqual(
			self::MAX_FALSE_POSITIVE_RATE,
			$metrics['false_positive_rate'],
			\sprintf( 'False positives: %d of %d clean submissions (%.3f%%).', $metrics['ham_flagged'], $metrics['ham'], $metrics['false_positive_rate'] * 100 )
		);

		self::assertGreaterThanOrEqual(
			self::MIN_RECALL,
			$metrics['recall'],
			\sprintf( 'Recall: %d of %d spam flagged (%.2f%%).', $metrics['spam_flagged'], $metrics['spam'], $metrics['recall'] * 100 )
		);
	}

	/**
	 * Scoring is deterministic: two runs produce identical metrics.
	 *
	 * @return void
	 */
	public function test_scoring_is_deterministic(): void {
		self::assertSame( $this->measure(), $this->measure() );
	}

	/**
	 * The metrics snapshot tracks scoring drift; refresh it deliberately.
	 *
	 * @return void
	 */
	public function test_metrics_match_the_committed_snapshot(): void {
		$path    = $this->snapshotPath();
		$current = $this->measure();

		if ( '1' === \getenv( 'CORPUS_WRITE_SNAPSHOT' ) ) {
			$encoded = \json_encode( $current, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES );

			self::assertIsString( $encoded );
			\file_put_contents( $path, $encoded . "\n" );

			return;
		}

		self::assertFileExists( $path, 'Commit tests/Corpus/metrics.snapshot.json.' );

		$expected = \json_decode( (string) \file_get_contents( $path ), true );

		self::assertIsArray( $expected );
		self::assertEquals(
			$expected,
			$current,
			'Scoring metrics changed. If intentional: update the ADR/weights, then run CORPUS_WRITE_SNAPSHOT=1 vendor/bin/phpunit --testsuite=corpus'
		);
	}

	/**
	 * Runs the pipeline over the corpus and returns aggregate metrics.
	 *
	 * @return array{ham:int,ham_flagged:int,spam:int,spam_flagged:int,false_positive_rate:float,recall:float,avg_score:float}
	 */
	private function measure(): array {
		$registry = new DetectorRegistry(
			array(
				new HoneypotDetector(),
				new TimeTrapDetector( 2 ),
				new DisposableEmailDetector(
					new ArrayDatasetProvider(
						array( DisposableEmailDetector::DATASET => array( 'domain' => CorpusGenerator::DISPOSABLE_DOMAINS ) )
					)
				),
				new TorExitDetector(
					new ArrayDatasetProvider(
						array( TorExitDetector::DATASET => array( 'ip' => CorpusGenerator::TOR_IPS ) )
					)
				),
				new KeywordDetector(),
			)
		);

		$pipeline = $registry->pipeline();
		$context  = new Context( 'site-hash', false, 'uk', 'corpus', new FrozenClock() );
		$ham      = 0;
		$hamFlags = 0;
		$spam     = 0;
		$spamHits = 0;
		$scoreSum = 0;

		foreach ( ( new CorpusGenerator() )->cases( self::CASES ) as $case ) {
			$decision  = $pipeline->process( $case['submission'], $context );
			$flagged   = Action::Allow !== $decision->action();
			$scoreSum += $decision->score()->value();

			if ( 'ham' === $case['label'] ) {
				++$ham;
				$hamFlags += $flagged ? 1 : 0;
				continue;
			}

			++$spam;
			$spamHits += $flagged ? 1 : 0;
		}

		return array(
			'ham'                 => $ham,
			'ham_flagged'         => $hamFlags,
			'spam'                => $spam,
			'spam_flagged'        => $spamHits,
			'false_positive_rate' => $ham > 0 ? \round( $hamFlags / $ham, 4 ) : 0.0,
			'recall'              => $spam > 0 ? \round( $spamHits / $spam, 4 ) : 0.0,
			'avg_score'           => \round( $scoreSum / self::CASES, 2 ),
		);
	}
}
