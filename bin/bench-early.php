<?php
/**
 * Bench gate for layer C (docs/EARLY-LAYER.md §11–§12): the owner's policy must cost microseconds on
 * the one request that can change state, and nothing at all on a page view.
 *
 * Two kinds of answer live here, and the second is the one that catches the real regression:
 *
 * 1. A p95 number for the dangerous path (an unsafe method with a policy in force), checked against the
 *    committed reference in `bench-baseline.json` + 0,05 ms — a budget, not a report.
 * 2. Hard invariants: a safe method (GET) never calls `peek()`/`consume()` and never builds the policy,
 *    so moving "read the policy" above "check the method" fails here before any percentile moves.
 *
 * Usage: php bin/bench-early.php [--iterations=20000] [--write-baseline] [--no-baseline]
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

namespace AntiSpam\Bin;

	use AntiSpam\Core\Contract\DatasetProviderInterface;
	use AntiSpam\Core\Contract\RateLimiterInterface;
	use AntiSpam\Core\Contract\SettingsRepositoryInterface;
	use AntiSpam\Core\Domain\DatasetId;
	use AntiSpam\Core\Domain\DatasetVersion;
	use AntiSpam\Core\Domain\EarlyPolicy;
	use AntiSpam\Core\Domain\EarlyRequest;
	use AntiSpam\Core\Domain\IpAddress;
	use AntiSpam\Core\Domain\RateLimitKey;
	use AntiSpam\Core\Domain\RateLimitPolicy;
	use AntiSpam\Core\Domain\RateLimitResult;
	use AntiSpam\Core\Domain\SettingKey;
	use AntiSpam\Core\Domain\SettingValue;
	use AntiSpam\Core\Domain\Subject;
	use AntiSpam\Core\Domain\UserAgent;
	use AntiSpam\Core\Engine\EarlyFlood;
	use AntiSpam\Core\Engine\EarlyLayer;
	use AntiSpam\Core\Support\NullEventDispatcher;
	use AntiSpam\Platform\WordPress\Adapter\WpRequestReader;
	use AntiSpam\Platform\WordPress\Hook\EarlyRequestGuard;
use AntiSpam\Tests\Support\CountingRateLimiter;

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

	require_once BENCH_ROOT . '/vendor/autoload.php';
require_once BENCH_ROOT . '/tests/Support/wp-cli-functions.php';

	/**
	 * Settings repository stub: every key answers its own default, so the numbers are production numbers.
	 */
	$settings = new class() implements SettingsRepositoryInterface {
		/**
		 * The key's own default, so the bench measures production numbers.
		 *
		 * @param SettingKey $key Setting.
		 * @return SettingValue
		 */
		public function get( SettingKey $key ): SettingValue {
			return $key->defaultValue();
		}

		/**
		 * Nothing writes in a bench.
		 *
		 * @param SettingKey   $key Setting.
		 * @param SettingValue $value Value.
		 * @return void
		 */
		public function set( SettingKey $key, SettingValue $value ): void {
			unset( $key, $value );
		}

		/**
		 * Constant revision.
		 *
		 * @return int
		 */
		public function revision(): int {
			return 1;
		}
	};

	$datasets = new class() implements DatasetProviderInterface {
		/**
		 * Version of the bench's list.
		 *
		 * @param DatasetId $id Dataset.
		 * @return DatasetVersion
		 */
		public function version( DatasetId $id ): DatasetVersion {
			unset( $id );

			return DatasetVersion::fromString( 'bench' );
		}

		/**
		 * Membership test: the list is empty, so every request reaches the policy work.
		 *
		 * @param DatasetId $id Dataset.
		 * @param Subject   $subject Subject.
		 * @return bool
		 */
		public function has( DatasetId $id, Subject $subject ): bool {
			unset( $id, $subject );

			return false;
		}

		/**
		 * No entries.
		 *
		 * @param DatasetId $id Dataset.
		 * @return iterable<string>
		 */
		public function entries( DatasetId $id ): iterable {
			unset( $id );

			return array();
		}
	};

	// The policy from docs/EARLY-LAYER.md §12.1 at its documented worst case: 20 routes, the requested path
	// matching the last one, three address blocks, two bot lists.
	$routes = array();

	for ( $route = 0; $route < 19; $route++ ) {
		$routes[] = array(
			'path'   => '/form-' . $route,
			'limit'  => 10,
			'window' => 300,
		);
	}

	$routes[] = array(
		'path'   => '/checkout*',
		'limit'  => 5,
		'window' => 60,
	);

	$built = EarlyPolicy::fromArray(
		array(
			'enabled'  => true,
			'hardMode' => false,
			'routes'   => $routes,
			'ips'      => array( '203.0.113.0/24', '198.51.100.0/24', '192.0.2.128/25' ),
			'allowIps' => array( '192.0.2.7', '192.0.2.99' ),
			'bots'     => array(
				'deny'  => array( 'bytespider', 'ahrefsbot' ),
				'allow' => array( 'gptbot' ),
			),
		)
	);

	if ( $built->isErr() ) {
		antispam_bail( 'FAIL bench-early: the reference policy no longer validates', 1 );
	}

	$policy = $built->unwrap();

	$layer = new EarlyLayer( $datasets, $settings );

	/**
	 * Builds a request view for the bench.
	 *
	 * @param string $method Method.
	 * @param string $path Path.
	 * @param string $ip Address.
	 * @return EarlyRequest
	 */
	$make = static function ( string $method, string $path, string $ip ): EarlyRequest {
		return new EarlyRequest(
			IpAddress::fromString( $ip ),
			$method,
			false,
			false,
			$path,
			UserAgent::fromString( 'Mozilla/5.0 (bench) early-layer' )
		);
	};

	$unsafe = $make( 'POST', '/checkout/confirm?step=2', '203.0.114.42' );
	$safe   = $make( 'GET', '/checkout/confirm?step=2', '203.0.114.42' );

	// --- Invariant 1: a safe method costs no limiter call at all (ADR-108 hard mode is off in this policy).
	$limiter = new CountingRateLimiter();
	$flood   = new EarlyFlood( $limiter, $settings );

	$read_only = $layer->assess( $safe, $policy );
	$flood->assess( $safe, $policy );

	if ( $read_only->isDenied() || 0 !== $limiter->peeks || 0 !== $limiter->consumed ) {
		antispam_bail(
			\sprintf(
				'FAIL bench-early: a GET spent the budget (peeks=%d consumed=%d) — safe methods must cost nothing',
				$limiter->peeks,
				$limiter->consumed
			),
			1
		);
	}

	// --- Invariant 2: the guard decides the method before it builds the policy (ADR-108).
	// The regression this catches is real: move `$this->policy()` above the method check and every page
	// view pays a licence verification plus a JSON parse — invisible in a p95 that only times POSTs.
	$server_backup = $_SERVER;
	$parses        = 0;

	$build_policy = static function () use ( $policy, &$parses ): EarlyPolicy {
		++$parses;

		return $policy;
	};

	// Unlicensed site: the factory answers a disabled policy without parsing anything.
	$unlicensed = static function () use ( &$parses ): EarlyPolicy {
		++$parses;

		return EarlyPolicy::disabled();
	};

	/**
	 * Runs the whole guard once for one request, without touching WordPress state.
	 *
	 * @param string   $method Method.
	 * @param \Closure $factory Policy factory.
	 * @return array{parses:int,peeks:int,consumed:int}
	 */
	$run_guard = static function ( string $method, \Closure $factory ) use ( $settings, $layer, &$parses ): array {
		$parses  = 0;
		$counter = new CountingRateLimiter();

		$_SERVER['REQUEST_METHOD']  = $method;
		$_SERVER['REMOTE_ADDR']     = '203.0.114.42';
		$_SERVER['REQUEST_URI']     = '/checkout/confirm?step=2';
		$_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (bench) early-layer';

		$guard = new EarlyRequestGuard(
			$layer,
			new NullEventDispatcher(),
			new EarlyFlood( $counter, $settings ),
			new WpRequestReader(),
			$factory
		);

		$guard->handle();

		return array(
			'parses'   => $parses,
			'peeks'    => $counter->peeks,
			'consumed' => $counter->consumed,
		);
	};

	/**
	 * Reads one counter out of a guard run, as a plain int (so the comparison is about the value, not
	 * the literal a static analyser can fold through the closure).
	 *
	 * @param array<string,int> $run Counters.
	 * @param string            $key Counter name.
	 * @return int
	 */
	$count = static function ( array $run, string $key ): int {
		$value = $run[ $key ] ?? null;

		return \is_int( $value ) ? $value : -1;
	};

	$on_get = $run_guard( 'GET', $build_policy );

	if ( 0 !== $count( $on_get, 'parses' ) || 0 !== $count( $on_get, 'peeks' ) || 0 !== $count( $on_get, 'consumed' ) ) {
		antispam_bail(
			\sprintf(
				'FAIL bench-early: a GET reached the policy or the limiter (policy=%d peeks=%d consumed=%d)',
				$on_get['parses'],
				$on_get['peeks'],
				$on_get['consumed']
			),
			1
		);
	}

	$on_post = $run_guard( 'POST', $build_policy );

	if ( 1 !== $count( $on_post, 'parses' ) || 1 !== $count( $on_post, 'peeks' ) || 1 !== $count( $on_post, 'consumed' ) ) {
		antispam_bail(
			\sprintf(
				'FAIL bench-early: one unsafe request must build the policy once and spend the window once (policy=%d peeks=%d consumed=%d)',
				$on_post['parses'],
				$on_post['peeks'],
				$on_post['consumed']
			),
			1
		);
	}

	$on_unlicensed = $run_guard( 'POST', $unlicensed );

	if ( 1 !== $count( $on_unlicensed, 'parses' ) ) {
		antispam_bail( 'FAIL bench-early: the policy factory must be asked exactly once per unsafe request', 1 );
	}

	$_SERVER = $server_backup;

	// --- The number: the dangerous path, one unsafe request with the owner's policy in force.
	// The limiter never fills, so every iteration pays the whole path (route match, address blocks, bot
	// markers, `peek()` and `consume()`) instead of measuring the cheap "window already spent" branch.
	$open_limiter = new class() implements RateLimiterInterface {
		/**
		 * Spends one unit.
		 *
		 * @param RateLimitKey    $key Bucket key.
		 * @param RateLimitPolicy $policy Shape of the limit.
		 * @return RateLimitResult
		 */
		public function consume( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
			unset( $key, $policy );

			return RateLimitResult::allowed( 9 );
		}

		/**
		 * Reads the window without spending from it.
		 *
		 * @param RateLimitKey    $key Bucket key.
		 * @param RateLimitPolicy $policy Shape of the limit.
		 * @return RateLimitResult
		 */
		public function peek( RateLimitKey $key, RateLimitPolicy $policy ): RateLimitResult {
			unset( $key, $policy );

			return RateLimitResult::allowed( 10 );
		}
	};

	$timed = new EarlyFlood( $open_limiter, $settings );

	$iterations = \max( 1, antispam_flag_int( 'iterations', 20000 ) );
	$samples    = array();

	for ( $iteration = 0; $iteration < 50; $iteration++ ) {
		$layer->assess( $unsafe, $policy );
		$timed->assess( $unsafe, $policy );
	}

	for ( $iteration = 0; $iteration < $iterations; $iteration++ ) {
		$start = \hrtime( true );

		$verdict = $layer->assess( $unsafe, $policy );

		if ( ! $verdict->isDenied() ) {
			$timed->assess( $unsafe, $policy );
		}

		$samples[] = ( \hrtime( true ) - $start ) / 1_000_000;
	}

	\sort( $samples );

	$p50 = antispam_percentile( $samples, 50 );
	$p95 = antispam_percentile( $samples, 95 );
	$p99 = antispam_percentile( $samples, 99 );

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite(
		\STDOUT,
		\sprintf( 'early layer: n=%d p50=%.4fms p95=%.4fms p99=%.4fms', $iterations, $p50, $p95, $p99 ) . \PHP_EOL
	);

	$baseline_path = BENCH_ROOT . '/bench-baseline.json';
	$argv_flags    = (array) ( $_SERVER['argv'] ?? array() );
	$allowance     = 0.05;

	if ( \in_array( '--write-baseline', $argv_flags, true ) ) {
		$decoded  = \is_readable( $baseline_path ) ? \json_decode( (string) \file_get_contents( $baseline_path ), true ) : null;
		$baseline = \is_array( $decoded ) ? $decoded : array();

		$baseline['early'] = array(
			'iterations' => $iterations,
			'p50_ms'     => \round( $p50, 5 ),
			'p95_ms'     => \round( $p95, 5 ),
			'p99_ms'     => \round( $p99, 5 ),
			'php'        => \PHP_VERSION,
			'created_at' => \gmdate( 'Y-m-d' ),
		);

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		if ( false === \file_put_contents( $baseline_path, \json_encode( $baseline, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES ) . \PHP_EOL ) ) {
			antispam_bail( 'FAIL bench-early: cannot write ' . $baseline_path, 1 );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
		\fwrite( \STDOUT, 'baseline written: ' . $baseline_path . ' (early)' . \PHP_EOL );
	}

	if ( ! \in_array( '--no-baseline', $argv_flags, true ) ) {
		if ( ! \is_readable( $baseline_path ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			\fwrite( \STDOUT, 'SKIP bench early baseline: bench-baseline.json not present (run --write-baseline).' . \PHP_EOL );
		} else {
			$decoded   = \json_decode( (string) \file_get_contents( $baseline_path ), true );
			$baseline  = \is_array( $decoded ) ? $decoded : array();
			$reference = \is_array( $baseline['early'] ?? null ) ? $baseline['early'] : array();
			$recorded  = \is_numeric( $reference['p95_ms'] ?? null ) ? (float) $reference['p95_ms'] : 0.0;

			if ( $recorded <= 0.0 ) {
				antispam_bail( 'FAIL bench-early: bench-baseline.json has no usable early.p95_ms (run --write-baseline)', 1 );
			}

			$limit = $recorded + $allowance;

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
			\fwrite(
				\STDOUT,
				\sprintf(
					'baseline: p95=%.4fms allowed<=%.4fms (+%.2fms, recorded %s on PHP %s)%s',
					$recorded,
					$limit,
					$allowance,
					(string) ( $reference['created_at'] ?? 'unknown' ),
					(string) ( $reference['php'] ?? 'unknown' ),
					\PHP_EOL
				)
			);

			if ( $p95 > $limit ) {
				antispam_bail(
					\sprintf( 'FAIL bench-early: p95 %.4fms exceeds baseline %.4fms + %.2fms', $p95, $recorded, $allowance ),
					1
				);
			}
		}
	}

	exit( 0 );
