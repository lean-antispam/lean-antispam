<?php
/**
 * Benchmark subject with the paid detectors switched on (docs/TESTING-FREE-PAID.md GAP-8, PR-5.6).
 *
 * The free factory measures the five detectors every install runs. This one adds what a paying site
 * runs on top — the site's own lists and, when the add-on is present, the two history-driven
 * detectors — so the T10 budget (warm p95 ≤ 5 ms, ≤ 2 MB per submission) is checked for the build
 * that actually sells them.
 *
 * Returns the same contract as `factory.php`: a callable that scores one fixed submission.
 *
 * @package AntiSpam\Tests\Bench
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Bench;

use AntiSpam\Core\Contract\CustomListInterface;
use AntiSpam\Core\Contract\StrikeLedgerInterface;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use AntiSpam\Core\Detector\CustomListDetector;
use AntiSpam\Core\Detector\DisposableEmailDetector;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Detector\TorExitDetector;
use AntiSpam\Core\Engine\DetectorRegistry;
use AntiSpam\Core\Support\ListMatcher;
use AntiSpam\Shared\SystemClock;
use AntiSpam\Tests\Support\ArrayDatasetProvider;
use DateTimeImmutable;

require_once \dirname( __DIR__, 2 ) . '/vendor/autoload.php';

// The add-on is a separate checkout (ADR-116): resolve it the same way the test bootstrap does, so
// `--with=paid` loads its detectors on a monorepo checkout and degrades to Core-only elsewhere.
$pro_dir = \AntiSpam\Tests\Support\AddonPresence::resolve( \dirname( __DIR__, 2 ) );

if ( null !== $pro_dir ) {
	if ( ! \defined( 'ABSPATH' ) ) {
		// The bench runs outside WordPress; `pro/autoload.php` requires the constant.
		\define( 'ABSPATH', \dirname( __DIR__, 2 ) . '/' );
	}

	require_once $pro_dir . '/autoload.php';
}

/**
 * The site's own list, in memory: real rows matched by the same `ListMatcher` the adapter uses, none of
 * which match the fixed submission. The cost being measured is the lookup every request pays — not a
 * block on the first detector, which would short-circuit the pipeline and flatter the number.
 */
$rows = array(
	array(
		'list_kind'    => 'deny',
		'subject_kind' => 'email',
		'pattern'      => '*@mailinator.com',
	),
	array(
		'list_kind'    => 'deny',
		'subject_kind' => 'domain',
		'pattern'      => '*.top',
	),
	array(
		'list_kind'    => 'deny',
		'subject_kind' => 'user_agent',
		'pattern'      => '*casino*',
	),
	array(
		'list_kind'    => 'allow',
		'subject_kind' => 'email',
		'pattern'      => 'editor@example.org',
	),
);

$lists = new class( $rows ) implements CustomListInterface {
	/**
	 * Rows of both lists.
	 *
	 * @param list<array{list_kind:string,subject_kind:string,pattern:string}> $rows Stored rows.
	 */
	public function __construct( private readonly array $rows ) {
	}

	/**
	 * No allow row matches the benchmark submission.
	 *
	 * @param Submission $submission Submission under test.
	 * @return bool
	 */
	public function allows( Submission $submission ): bool {
		return array() !== ListMatcher::matching( $this->rows, 'allow', $submission );
	}

	/**
	 * Deny patterns that really match the submission.
	 *
	 * @param Submission $submission Submission under test.
	 * @return list<string>
	 */
	public function denies( Submission $submission ): array {
		$matched = array();

		foreach ( ListMatcher::matching( $this->rows, 'deny', $submission ) as $row ) {
			$matched[] = $row['pattern'];
		}

		return $matched;
	}
};

$detectors = array(
	new HoneypotDetector(),
	new TimeTrapDetector( 2 ),
	new DisposableEmailDetector(
		new ArrayDatasetProvider( array( DisposableEmailDetector::DATASET => array( 'domain' => array( 'mailinator.com' ) ) ) )
	),
	new TorExitDetector(
		new ArrayDatasetProvider( array( TorExitDetector::DATASET => array( 'ip' => array( '100.42.29.161' ) ) ) )
	),
	new KeywordDetector(),
	new CustomListDetector( $lists ),
);

// The add-on's detectors live in `pro/` and are not in the WordPress.org build, so the benchmark has
// to keep working without them — the same skip rule the test suites follow (ADR-116).
if ( \defined( 'ANTISPAM_PRO_DIR' ) && \class_exists( \AntiSpam\Pro\RepeatOffenderDetector::class ) ) {
	$ledger = new class() implements StrikeLedgerInterface {
		/**
		 * A subject with no history: the measurement is the lookup, not a block.
		 *
		 * @param Subject $subject Hashed subject.
		 * @param int     $window_seconds Window in seconds.
		 * @return int
		 */
		public function strikes( Subject $subject, int $window_seconds ): int {
			unset( $subject, $window_seconds );

			return 0;
		}

		/**
		 * A body seen once: no repeat.
		 *
		 * @param string $fingerprint Content fingerprint.
		 * @param int    $window_seconds Window in seconds.
		 * @return int
		 */
		public function repeats( string $fingerprint, int $window_seconds ): int {
			unset( $fingerprint, $window_seconds );

			return 0;
		}
	};

	$detectors[] = new \AntiSpam\Pro\RepeatOffenderDetector( $ledger );
	$detectors[] = new \AntiSpam\Pro\CampaignHashDetector( $ledger );
}

$registry = new DetectorRegistry( $detectors );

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
