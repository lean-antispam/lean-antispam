<?php
/**
 * Dataset manifest tooling — ADR-001/ADR-004: every bundled dataset is hash-pinned and licensed.
 *
 * Usage:
 *   php bin/hash-dataset.php           # rewrite datasets/manifest.json
 *   php bin/hash-dataset.php --check    # fail if the manifest is stale (used by release:check)
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

namespace AntiSpam\Bin;

require_once __DIR__ . '/lib/dataset-manifest.php';

const DATASET_ROOT = __DIR__ . '/../datasets';

$check_mode = \in_array( '--check', (array) ( $_SERVER['argv'] ?? array() ), true );
$manifest   = DATASET_ROOT . '/manifest.json';
$entries    = antispam_dataset_entries( DATASET_ROOT );

if ( array() !== $entries && ! \is_readable( DATASET_ROOT . '/LICENSE.md' ) ) {
	antispam_dataset_bail( 'FAIL: datasets/LICENSE.md is required before shipping any dataset (ADR-001).', 1 );
}

$expected = antispam_dataset_manifest( $entries );

if ( $check_mode ) {
	$current = \is_readable( $manifest ) ? (string) \file_get_contents( $manifest ) : '';

	if ( $current !== $expected ) {
		antispam_dataset_bail( 'FAIL: datasets/manifest.json is stale — run `composer dataset:hash`.', 1 );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite( \STDOUT, \sprintf( 'datasets: %d file(s), manifest up to date%s', \count( $entries ), \PHP_EOL ) );
	exit( 0 );
}

if ( false === \file_put_contents( $manifest, $expected ) ) {
	antispam_dataset_bail( 'FAIL: cannot write datasets/manifest.json.', 1 );
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
\fwrite( \STDOUT, \sprintf( 'datasets: %d file(s) hashed → datasets/manifest.json%s', \count( $entries ), \PHP_EOL ) );
exit( 0 );
