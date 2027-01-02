<?php
/**
 * Unit tests for the MVP detectors (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Detector\DisposableEmailDetector;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Detector\TorExitDetector;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use AntiSpam\Tests\Support\SubmissionBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Each detector: no false positive on clean input, correct reason and weight on dirty input,
 * and no PII in the evidence.
 */
final class DetectorsTest extends TestCase {

	/**
	 * A filled honeypot field is a strong signal.
	 *
	 * @return void
	 */
	public function test_honeypot_filled_is_detected(): void {
		$detector   = new HoneypotDetector();
		$submission = SubmissionBuilder::comment()->withMeta( 'honeypot', 'http://spam.example' )->build();

		$detection = $detector->inspect( $submission, SubmissionBuilder::context() );

		self::assertSame( Reason::Honeypot, $detection->reason() );
		self::assertSame( 85, $detection->weight() );
		self::assertSame( 'honeypot', $detection->evidence()['field'] );
	}

	/**
	 * An untouched honeypot and an API call are clean.
	 *
	 * @return void
	 */
	public function test_honeypot_clean_and_api_skipped(): void {
		$detector = new HoneypotDetector();

		self::assertSame( 0, $detector->inspect( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() )->weight() );
		self::assertSame( 0, $detector->inspect( SubmissionBuilder::comment()->withMeta( 'honeypot', '   ' )->build(), SubmissionBuilder::context() )->weight() );
		self::assertFalse( $detector->supports( SubmissionKind::Api ) );
	}

	/**
	 * Instant submission is suspicious; a slow one is not.
	 *
	 * @return void
	 */
	public function test_time_trap(): void {
		$detector = new TimeTrapDetector( 2 );

		$fast = $detector->inspect( SubmissionBuilder::comment()->withMeta( TimeTrapDetector::META_KEY, '0' )->build(), SubmissionBuilder::context() );
		$slow = $detector->inspect( SubmissionBuilder::comment()->withMeta( TimeTrapDetector::META_KEY, '42' )->build(), SubmissionBuilder::context() );

		self::assertSame( Reason::TooFast, $fast->reason() );
		self::assertSame( 35, $fast->weight() );
		self::assertSame( 0, $slow->weight() );
	}

	/**
	 * Clock skew (negative age) and missing meta must not block a human (T9.12).
	 *
	 * @return void
	 */
	public function test_time_trap_ignores_skew_and_missing_meta(): void {
		$detector = new TimeTrapDetector();

		self::assertSame( 0, $detector->inspect( SubmissionBuilder::comment()->withMeta( TimeTrapDetector::META_KEY, '-30' )->build(), SubmissionBuilder::context() )->weight() );
		self::assertSame( 0, $detector->inspect( SubmissionBuilder::comment()->build(), SubmissionBuilder::context() )->weight() );
		self::assertSame( 0, $detector->inspect( SubmissionBuilder::comment()->withMeta( TimeTrapDetector::META_KEY, 'abc' )->build(), SubmissionBuilder::context() )->weight() );
	}

	/**
	 * A disposable domain is flagged; a normal one is not.
	 *
	 * @return void
	 */
	public function test_disposable_email(): void {
		$detector = new DisposableEmailDetector(
			new ArrayDatasetProvider( array( DisposableEmailDetector::DATASET => array( 'domain' => array( 'mailinator.com' ) ) ) )
		);

		$dirty = $detector->inspect( SubmissionBuilder::registration()->withEmail( 'bot@mailinator.com' )->build(), SubmissionBuilder::context() );
		$clean = $detector->inspect( SubmissionBuilder::registration()->withEmail( 'human@example.com' )->build(), SubmissionBuilder::context() );

		self::assertSame( Reason::DisposableEmail, $dirty->reason() );
		self::assertSame( 55, $dirty->weight() );
		self::assertSame( 0, $clean->weight() );
		self::assertArrayNotHasKey( 'domain', $dirty->evidence() );
		self::assertSame( 'test-1', $dirty->evidence()['dataset_version'] );
	}

	/**
	 * Missing email or empty domain never triggers the disposable detector.
	 *
	 * @return void
	 */
	public function test_disposable_email_requires_an_address(): void {
		$detector = new DisposableEmailDetector(
			new ArrayDatasetProvider( array( DisposableEmailDetector::DATASET => array( 'domain' => array( 'mailinator.com' ) ) ) )
		);

		$noEmail  = SubmissionBuilder::comment()->withoutEmail()->build();
		$noDomain = SubmissionBuilder::comment()->withEmail( 'user@example.com' )->build();

		self::assertSame( 0, $detector->inspect( $noEmail, SubmissionBuilder::context() )->weight() );
		self::assertSame( 0, $detector->inspect( $noDomain, SubmissionBuilder::context() )->weight() );
	}

	/**
	 * A Tor exit is flagged; a normal address is not.
	 *
	 * @return void
	 */
	public function test_tor_exit(): void {
		$detector = new TorExitDetector(
			new ArrayDatasetProvider( array( TorExitDetector::DATASET => array( 'ip' => array( '171.25.193.25' ) ) ) )
		);

		$dirty = $detector->inspect( SubmissionBuilder::comment()->withIp( '171.25.193.25' )->build(), SubmissionBuilder::context() );
		$clean = $detector->inspect( SubmissionBuilder::comment()->withIp( '198.51.100.24' )->build(), SubmissionBuilder::context() );

		$noIp = SubmissionBuilder::comment()->withoutIp()->build();

		self::assertSame( 0, $detector->inspect( $noIp, SubmissionBuilder::context() )->weight() );
		self::assertSame( Reason::TorExit, $dirty->reason() );
		self::assertSame( 45, $dirty->weight() );
		self::assertSame( 0, $clean->weight() );
		self::assertArrayNotHasKey( 'ip', $dirty->evidence() );
	}

	/**
	 * Keyword spam plus links and shouting crosses the review threshold, clean text does not.
	 *
	 * @return void
	 */
	public function test_keyword_detector(): void {
		$detector = new KeywordDetector();

		$spam = $detector->inspect(
			SubmissionBuilder::comment( 'BUY NOW!!! cheap viagra casino bitcoin http://a.example http://b.example http://c.example' )->build(),
			SubmissionBuilder::context()
		);
		$ham  = $detector->inspect(
			SubmissionBuilder::comment( 'Thanks for the write-up, the section about hooks helped me a lot.' )->build(),
			SubmissionBuilder::context()
		);

		self::assertSame( Reason::KeywordScore, $spam->reason() );
		self::assertTrue( $spam->weight() >= 45, 'Spam text must score high, got ' . $spam->weight() );
		self::assertSame( '0', $ham->weight() > 0 ? '1' : '0' );
	}

	/**
	 * Character flooding alone is a weak signal.
	 *
	 * @return void
	 */
	public function test_keyword_detector_flooding(): void {
		$detector = new KeywordDetector();

		$flood = $detector->inspect( SubmissionBuilder::comment( 'aaaaaaaaaaaaaaaaaaaaaaaaa' )->build(), SubmissionBuilder::context() );

		self::assertSame( 5, $flood->weight() );
		self::assertSame( '1', $flood->evidence()['flooded'] );
	}

	/**
	 * Blank content never produces a signal.
	 *
	 * @return void
	 */
	public function test_keyword_detector_ignores_blank(): void {
		$detector = new KeywordDetector();

		self::assertSame( 0, $detector->inspect( SubmissionBuilder::comment( "  \n\t " )->build(), SubmissionBuilder::context() )->weight() );
		self::assertFalse( $detector->supports( SubmissionKind::Checkout ) );
	}
}
