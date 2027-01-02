<?php
/**
 * Scoring benchmark harness — budgets from docs/TESTING.md T10.
 *
 * The harness is stage-independent on purpose: it measures whatever
 * `tests/Bench/factory.php` returns, so the subject under test (the Core pipeline)
 * lands in stage S1/S2 without touching this file.
 *
 * factory.php contract: `return callable(int $iteration): void;`
 *
 * Usage: php bin/bench-scoring.php [--iterations=2000] [--budget-p95=5] [--memory]
 *        php bin/bench-scoring.php --dataset [--json]   # cold start; --json measures the JSON path
 *                                   [--write-baseline] [--no-baseline] [--max-regression=20]
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

namespace AntiSpam\Bin;

const BENCH_ROOT = __DIR__ . '/..';

/**
 * Exit with a human-readable note (never a fatal error in CI).
 *
 * @param string $message Message.
 * @param int    $code Exit code.
 * @return never
 */
function antispam_bail( string $message, int $code ): never {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite( \STDERR, $message . \PHP_EOL );
	exit( $code );
}

/**
 * Reads an integer CLI flag.
 *
 * @param string $name Flag name without dashes.
 * @param int    $fallback Fallback value.
 * @return int
 */
function antispam_flag_int( string $name, int $fallback ): int {
	foreach ( (array) ( $_SERVER['argv'] ?? array() ) as $argument ) {
		if ( ! \is_string( $argument ) ) {
			continue;
		}

		$prefix = '--' . $name . '=';

		if ( \str_starts_with( $argument, $prefix ) ) {
			return (int) \substr( $argument, \strlen( $prefix ) );
		}
	}

	return $fallback;
}

/**
 * Reads a string CLI flag.
 *
 * @param string $name Flag name without dashes.
 * @param string $fallback Fallback value.
 * @return string
 */
function antispam_flag_value( string $name, string $fallback ): string {
	foreach ( (array) ( $_SERVER['argv'] ?? array() ) as $argument ) {
		if ( ! \is_string( $argument ) ) {
			continue;
		}

		$prefix = '--' . $name . '=';

		if ( \str_starts_with( $argument, $prefix ) ) {
			return \substr( $argument, \strlen( $prefix ) );
		}
	}

	return $fallback;
}

/**
 * Percentile of a sorted sample.
 *
 * @param list<float> $sorted Ascending samples.
 * @param float       $percent Percentile 0..100.
 * @return float
 */
function antispam_percentile( array $sorted, float $percent ): float {
	if ( array() === $sorted ) {
		return 0.0;
	}

	$index = (int) \ceil( ( $percent / 100 ) * \count( $sorted ) ) - 1;
	$index = \max( 0, \min( $index, \count( $sorted ) - 1 ) );

	return $sorted[ $index ];
}

$argv_all = (array) ( $_SERVER['argv'] ?? array() );

// Cold-start profile (T10, S6): every scored request builds a provider, so the interesting number is
// "fresh provider + both datasets loaded + one decision", measured as a median over several rounds
// (one sample on a noisy machine is noise, not a measurement).
if ( \in_array( '--dataset', $argv_all, true ) ) {
	$budget_cold = antispam_flag_int( 'budget-cold', 100 );
	$runs        = \max( 1, antispam_flag_int( 'cold-runs', 5 ) );
	$samples     = array();
	$decision    = null;

	require_once BENCH_ROOT . '/vendor/autoload.php';

	$clock      = new \AntiSpam\Shared\SystemClock();
	$submission = new \AntiSpam\Core\Domain\Submission(
		\AntiSpam\Core\Domain\SubmissionId::fromString( 'cold-probe' ),
		\AntiSpam\Core\Domain\SubmissionKind::Comment,
		\AntiSpam\Core\Domain\IpAddress::fromString( '203.0.113.42' ),
		\AntiSpam\Core\Domain\EmailAddress::fromString( 'cold@mailinator.com' ),
		\AntiSpam\Core\Domain\UserAgent::fromString( 'cold-start probe' ),
		\AntiSpam\Core\Domain\Content::fromString( 'buy cheap stuff http://spam.test' ),
		array(),
		$clock->now()
	);
	$context    = new \AntiSpam\Core\Domain\Context( 'bench', false, 'uk', 'req-cold', $clock );

	// `--stamped` measures what a running site sees *after* its first request: the stamp says these files
	// were already hashed, so 520 KB is read and not re-hashed (ADR-091).
	$stamped = \in_array( '--stamped', (array) ( $_SERVER['argv'] ?? array() ), true );

	for ( $round = 0; $round < $runs; $round++ ) {
		$started = \hrtime( true );

		$json = new \AntiSpam\Shared\JsonDatasetProvider(
			array(
				'disposable-domains' => BENCH_ROOT . '/datasets/disposable-domains.json',
				'tor-exit-nodes'     => BENCH_ROOT . '/datasets/tor-exit-nodes.json',
			),
			BENCH_ROOT . '/datasets/manifest.json'
		);

		// What ships is the compiled path (ADR-090); `--json` measures the old one for comparison, so a
		// regression in either is a number someone had to look at.
		$datasets = \in_array( '--json', (array) ( $_SERVER['argv'] ?? array() ), true )
			? $json
			: new \AntiSpam\Shared\PackedDatasetProvider(
				array(
					'disposable-domains' => array(
						'bloom' => BENCH_ROOT . '/datasets/disposable-domains.bloom',
						'idx'   => BENCH_ROOT . '/datasets/disposable-domains.idx',
					),
				),
				$json,
				BENCH_ROOT . '/datasets/manifest.json',
				$stamped ? new class() implements \AntiSpam\Shared\DatasetStampInterface {
					/**
					 * Claims the pins from the manifest, as a warmed option would.
					 *
					 * @param string $name File name.
					 * @param int    $modified_at Mtime.
					 * @param int    $bytes Size.
					 * @return string|null
					 */
					public function verified( string $name, int $modified_at, int $bytes ): ?string {
						unset( $modified_at, $bytes );

						$manifest = \json_decode( (string) \file_get_contents( BENCH_ROOT . '/datasets/manifest.json' ), true );
						$pinned   = \is_array( $manifest ) ? ( $manifest['datasets'][ $name ]['sha256'] ?? null ) : null;

						return \is_string( $pinned ) ? $pinned : null;
					}

					/**
					 * Nothing to store: the claim is already the manifest's.
					 *
					 * @param string $name File name.
					 * @param int    $modified_at Mtime.
					 * @param int    $bytes Size.
					 * @param string $sha256 Hash.
					 * @return void
					 */
					public function remember( string $name, int $modified_at, int $bytes, string $sha256 ): void {
						unset( $name, $modified_at, $bytes, $sha256 );
					}
				} : null
			);

		$pipeline = \AntiSpam\Core\Engine\Pipeline::withDetectors(
			array(
				new \AntiSpam\Core\Detector\DisposableEmailDetector( $datasets ),
				new \AntiSpam\Core\Detector\TorExitDetector( $datasets ),
			)
		);

		$decision  = $pipeline->process( $submission, $context );
		$samples[] = ( \hrtime( true ) - $started ) / 1_000_000;
	}

	\sort( $samples );
	$median = antispam_percentile( $samples, 50 );
	$worst  = $samples[ \count( $samples ) - 1 ];

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite(
		\STDOUT,
		\sprintf(
			'cold start (%s): median=%.2fms worst=%.2fms over %d rounds (datasets loaded, first decision=%s, budget median<=%dms)%s',
			\in_array( '--json', (array) ( $_SERVER['argv'] ?? array() ), true ) ? 'json' : ( $stamped ? 'packed+stamp' : 'packed' ),
			$median,
			$worst,
			$runs,
			null === $decision ? 'none' : $decision->action()->value,
			$budget_cold,
			\PHP_EOL
		)
	);

	if ( $median > (float) $budget_cold ) {
		antispam_bail( \sprintf( 'FAIL bench cold start: median %.2fms exceeds budget %dms', $median, $budget_cold ), 1 );
	}

	exit( 0 );
}

$with = antispam_flag_value( 'with', 'free' );

if ( ! \in_array( $with, array( 'free', 'paid' ), true ) ) {
	antispam_bail( 'FAIL bench-scoring: --with must be free or paid', 2 );
}

$factory_path = BENCH_ROOT . '/tests/Bench/' . ( 'paid' === $with ? 'factory-paid.php' : 'factory.php' );

if ( ! \is_readable( $factory_path ) ) {
	antispam_bail( 'SKIP bench-scoring: ' . \basename( $factory_path ) . ' not present (added in stage S1/S2).', 0 );
}

$benchmark = require $factory_path;

if ( ! \is_callable( $benchmark ) ) {
	antispam_bail( 'FAIL bench-scoring: tests/Bench/factory.php must return a callable.', 1 );
}

$iterations  = \max( 1, antispam_flag_int( 'iterations', 2000 ) );
$budget_p95  = antispam_flag_int( 'budget-p95', 5 );
$memory_mode = \in_array( '--memory', (array) ( $_SERVER['argv'] ?? array() ), true );

$samples      = array();
$memory_delta = 0;

// Warm-up keeps the first-call opcache/JIT cost out of the percentile sample.
for ( $warmup = 0; $warmup < 50; $warmup++ ) {
	$benchmark( $warmup );
}

if ( $memory_mode ) {
	\gc_collect_cycles();
	$memory_before = \memory_get_usage();
}

for ( $iteration = 0; $iteration < $iterations; $iteration++ ) {
	$start = \hrtime( true );
	$benchmark( $iteration );
	$samples[] = ( \hrtime( true ) - $start ) / 1_000_000;
}

if ( $memory_mode ) {
	$memory_delta = \memory_get_usage() - $memory_before;
}

\sort( $samples );

$p50  = antispam_percentile( $samples, 50 );
$p95  = antispam_percentile( $samples, 95 );
$p99  = antispam_percentile( $samples, 99 );
$line = \sprintf( 'scoring: n=%d p50=%.3fms p95=%.3fms p99=%.3fms (budget p95<=%dms)', $iterations, $p50, $p95, $p99, $budget_p95 );

if ( $memory_mode ) {
	$line .= \sprintf( ' memory_delta=%.2fMB', $memory_delta / 1_048_576 );
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
\fwrite( \STDOUT, $line . \PHP_EOL );

if ( $p95 > (float) $budget_p95 ) {
	antispam_bail( \sprintf( 'FAIL bench-scoring: p95 %.3fms exceeds budget %dms', $p95, $budget_p95 ), 1 );
}

// T10: keep a committed baseline and fail on a regression larger than the allowed percentage.
$baseline_path = BENCH_ROOT . '/bench-baseline.json';
$max_regress   = \max( 0, antispam_flag_int( 'max-regression', 20 ) );
$argv_flags    = (array) ( $_SERVER['argv'] ?? array() );

if ( \in_array( '--write-baseline', $argv_flags, true ) ) {
	$entry = array(
		'iterations' => $iterations,
		'p50_ms'     => \round( $p50, 4 ),
		'p95_ms'     => \round( $p95, 4 ),
		'p99_ms'     => \round( $p99, 4 ),
		'php'        => \PHP_VERSION,
		'created_at' => \gmdate( 'Y-m-d' ),
	);

	if ( 'paid' === $with ) {
		// The paid detectors are a superset of the free set, so they get their own block in the same
		// reference file: one baseline never overwrites the other (docs/TESTING-FREE-PAID.md GAP-8).
		$existing = \is_readable( $baseline_path ) ? \json_decode( (string) \file_get_contents( $baseline_path ), true ) : null;
		$baseline = \is_array( $existing ) ? $existing : array();

		$baseline['note'] = 'Committed reference for T10. Regenerate with bin/bench-scoring.php --write-baseline on an idle machine.';
		$baseline['paid'] = $entry;
	} else {
		$baseline = array_merge(
			array(
				'note' => 'Committed reference for T10. Regenerate with bin/bench-scoring.php --write-baseline on an idle machine.',
			),
			$entry
		);
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
	if ( false === \file_put_contents( $baseline_path, \json_encode( $baseline, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES ) . \PHP_EOL ) ) {
		antispam_bail( 'FAIL bench-scoring: cannot write ' . $baseline_path, 1 );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite( \STDOUT, 'baseline written: ' . $baseline_path . \PHP_EOL );
}

if ( ! \in_array( '--no-baseline', $argv_flags, true ) ) {
	if ( ! \is_readable( $baseline_path ) ) {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		\fwrite( \STDOUT, 'SKIP bench baseline: bench-baseline.json not present (run --write-baseline).' . \PHP_EOL );
	} else {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
		$raw          = (string) \file_get_contents( $baseline_path );
		$decoded      = \json_decode( $raw, true );
		$baseline     = \is_array( $decoded ) ? $decoded : array();
		$reference    = 'paid' === $with ? ( $baseline['paid'] ?? null ) : $baseline;
		$baseline_p95 = \is_array( $reference ) && \is_numeric( $reference['p95_ms'] ?? null ) ? (float) $reference['p95_ms'] : 0.0;

		if ( $baseline_p95 <= 0.0 ) {
			antispam_bail( 'FAIL bench-scoring: bench-baseline.json has no usable ' . ( 'paid' === $with ? 'paid.p95_ms' : 'p95_ms' ), 1 );
		}

		$limit = $baseline_p95 * ( 1 + ( $max_regress / 100 ) );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		\fwrite(
			\STDOUT,
			\sprintf(
				'baseline: p95=%.3fms allowed<=%.3fms (+%d%%, recorded %s on PHP %s)%s',
				$baseline_p95,
				$limit,
				$max_regress,
				(string) ( $baseline['created_at'] ?? 'unknown' ),
				(string) ( $baseline['php'] ?? 'unknown' ),
				\PHP_EOL
			)
		);

		if ( $p95 > $limit ) {
			antispam_bail(
				\sprintf( 'FAIL bench-scoring: p95 %.3fms regressed more than %d%% over baseline %.3fms', $p95, $max_regress, $baseline_p95 ),
				1
			);
		}
	}
}

exit( 0 );
