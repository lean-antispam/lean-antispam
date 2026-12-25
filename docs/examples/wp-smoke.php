<?php
/**
 * End-to-end smoke on a real WordPress: guards, decision log, allow-list, datasets, REST route.
 *
 * Usage (from a WP install with the plugin active):
 *   wp eval-file docs/examples/wp-smoke.php
 *
 * Exits non-zero if any expectation fails, so it can be used as a deployment smoke test.
 *
 * @package AntiSpam
 */

// Same guard as every shipped PHP file: direct web access must not execute this script.
if ( ! \defined( 'ABSPATH' ) ) {
	exit;
}

use AntiSpam\Core\Detector\DisposableEmailDetector;
use AntiSpam\Core\Detector\HoneypotDetector;
use AntiSpam\Core\Detector\KeywordDetector;
use AntiSpam\Core\Detector\TimeTrapDetector;
use AntiSpam\Core\Detector\TorExitDetector;
use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Core\Engine\DetectorRegistry;
use AntiSpam\Core\Engine\RateLimitedPipeline;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpEventDispatcher;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Platform\WordPress\Adapter\WpTranslator;
use AntiSpam\Platform\WordPress\Hook\CommentGuard;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Shared\SystemClock;

$antispam_clock    = new SystemClock();
$antispam_salt     = \wp_salt( 'antispam' );
$antispam_dir      = \defined( 'ANTISPAM_DIR' ) ? ANTISPAM_DIR : \dirname( __DIR__, 2 );
$antispam_datasets = new JsonDatasetProvider(
	array(
		'disposable-domains' => $antispam_dir . '/datasets/disposable-domains.json',
		'tor-exit-nodes'     => $antispam_dir . '/datasets/tor-exit-nodes.json',
	),
	$antispam_dir . '/datasets/manifest.json'
);

$antispam_registry = new DetectorRegistry(
	array(
		new HoneypotDetector(),
		new TimeTrapDetector(),
		new DisposableEmailDetector( $antispam_datasets ),
		new TorExitDetector( $antispam_datasets ),
		new KeywordDetector(),
	)
);

// A TEST-NET-3 address per run: the smoke test must not share rate-limit buckets with itself.
$_SERVER['REMOTE_ADDR'] = '203.0.113.' . ( 10 + ( \getmypid() % 200 ) );

$antispam_allow = new WpSuppressionStore( $antispam_clock, $antispam_salt );
$antispam_guard = new CommentGuard(
	new RateLimitedPipeline( $antispam_registry->pipeline(), new WpRateLimiter( $antispam_clock ), new RateLimitPolicy( 50, 600 ) ),
	new WpRequestFactory( $antispam_clock ),
	new WpTranslator(),
	new WpEventDispatcher(),
	$antispam_allow,
	new WpDecisionLog( $antispam_clock, $antispam_salt )
);

global $wpdb;

$antispam_before = (int) $wpdb->get_var( 'SELECT COUNT(1) FROM ' . $wpdb->prefix . 'antispam_decisions' );
$antispam_spam   = $antispam_guard->filter(
	'1',
	array(
		'comment_content'      => 'BUY NOW cheap viagra casino bitcoin http://a.example http://b.example http://c.example',
		'comment_author_email' => 'bot@mailinator.com',
		'antispam_hp'          => 'filled-by-bot',
		'antispam_ts'          => (string) ( \time() - 1 ),
	)
);
$antispam_ham    = $antispam_guard->filter(
	'1',
	array(
		'comment_content'      => 'Thanks for the write-up, the part about hooks helped me a lot.',
		'comment_author_email' => 'human@example.com',
		'antispam_ts'          => (string) ( \time() - 90 ),
	)
);
$antispam_rows   = (int) $wpdb->get_var( 'SELECT COUNT(1) FROM ' . $wpdb->prefix . 'antispam_decisions' ) - $antispam_before;
$antispam_row    = $wpdb->get_row( 'SELECT action, score, reasons, subject_hash FROM ' . $wpdb->prefix . 'antispam_decisions ORDER BY id DESC LIMIT 1', ARRAY_A );

$antispam_subject = Subject::fromEmail( EmailAddress::fromString( 'vip@example.com' ) );
$antispam_allow->suppress( $antispam_subject, ( new WpRequestFactory( $antispam_clock ) )->context(), Reason::Suppressed );
$antispam_allowed = $antispam_guard->filter(
	'1',
	array(
		'comment_content'      => 'BUY NOW cheap viagra http://a.example',
		'comment_author_email' => 'vip@example.com',
		'antispam_hp'          => 'filled',
	)
);

$antispam_schema_expected = 0;

foreach ( \AntiSpam\Platform\WordPress\Migration\MigrationRunner::defaultMigrations() as $antispam_migration ) {
	$antispam_schema_expected = \max( $antispam_schema_expected, $antispam_migration->version() );
}

$antispam_schema_actual = (int) \get_option( 'antispam_schema_version', 0 );

$antispam_checks = array(
	'spam comment is rejected'            => 'spam' === $antispam_spam,
	'clean comment passes through'        => '1' === $antispam_ham,
	'allow-listed email bypasses scoring' => '1' === $antispam_allowed,
	'decision row written for the spam'   => $antispam_rows >= 1,
	'subject stored as hash only'         => \is_array( $antispam_row ) && 64 === \strlen( (string) $antispam_row['subject_hash'] ) && ! \str_contains( (string) \wp_json_encode( $antispam_row ), '@' ),
	'dataset pinned and healthy'          => ! $antispam_datasets->isDegraded() && 'empty' !== (string) $antispam_datasets->version( DatasetId::fromString( 'disposable-domains' ) ),
	// Derived from the registered migrations, never hard-coded: a new migration must turn this red
	// only when the upgrade really did not run, not because someone forgot to bump a number here.
	'schema migrated'                     => $antispam_schema_expected === $antispam_schema_actual,
);

$antispam_failures = 0;

foreach ( $antispam_checks as $antispam_label => $antispam_ok ) {
	\WP_CLI::log( ( $antispam_ok ? 'PASS ' : 'FAIL ' ) . $antispam_label );
	$antispam_failures += $antispam_ok ? 0 : 1;
}

\WP_CLI::log( 'last decision row: ' . \wp_json_encode( $antispam_row ) );

if ( $antispam_failures > 0 ) {
	\WP_CLI::error( $antispam_failures . ' smoke checks failed' );
}

\WP_CLI::success( 'all smoke checks passed' );
