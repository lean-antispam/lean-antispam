<?php
/**
 * Benchmark subject for bin/bench-scoring.php (ADR-014).
 *
 * Returns a callable that scores one fixed submission with the full detector set — no file I/O,
 * so the measured number is pure scoring cost.
 *
 * @package AntiSpam\Tests\Bench
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Bench;

use AntiSpam\Core\Detector\DisposableEmailDetector;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Detector\TorExitDetector;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Engine\DetectorRegistry;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use DateTimeImmutable;

require_once \dirname( __DIR__, 2 ) . '/vendor/autoload.php';

$registry = new DetectorRegistry(
	array(
		new HoneypotDetector(),
		new TimeTrapDetector( 2 ),
		new DisposableEmailDetector(
			new ArrayDatasetProvider( array( DisposableEmailDetector::DATASET => array( 'domain' => array( 'mailinator.com' ) ) ) )
		),
		new TorExitDetector(
			new ArrayDatasetProvider( array( TorExitDetector::DATASET => array( 'ip' => array( '100.42.29.161' ) ) ) )
		),
		new KeywordDetector(),
	)
);

$pipeline   = $registry->pipeline();
$context    = new Context( 'site-hash', false, 'uk', 'bench', new SystemClock() );
$submission = new Submission(
	SubmissionId::fromString( 'bench-1' ),
	SubmissionKind::Comment,
	IpAddress::fromString( '198.51.100.24' ),
	EmailAddress::fromString( 'human@example.com' ),
	UserAgent::fromString( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0' ),
	Content::fromString( 'Great explanation of the trade-offs, especially the latency numbers. We run it on two staging sites now.' ),
	array( 'form_age_seconds' => '42' ),
	new DateTimeImmutable( '2026-01-01T00:00:00+00:00' )
);

return static function ( int $iteration ) use ( $pipeline, $submission, $context ): void {
	unset( $iteration );
	$pipeline->process( $submission, $context );
};
