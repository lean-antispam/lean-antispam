<?php
/**
 * Compiles the JSON datasets into the packed artifacts the provider loads (ADR-090).
 *
 * Usage:
 *   php bin/compile-datasets.php            # write datasets/<name>.bloom and .idx
 *   php bin/compile-datasets.php --check     # fail if an artifact is stale (used by release:check)
 *
 * The JSON stays the source of truth — licence, reviewability and the one file a human can read — and
 * this script is the only thing that turns it into bytes. Deterministic: the same JSON compiles to the
 * same artifact, byte for byte, or `release:check` could not prove the shipped files were built from
 * the shipped source.
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

namespace AntiSpam\Bin;

use AntiSpam\Shared\PackedDataset;

require_once __DIR__ . '/../vendor/autoload.php';

const DATASET_ROOT = __DIR__ . '/../datasets';

/**
 * Datasets that have a compiled form, and the JSON they come from.
 *
 * `tor-exit-nodes` is deliberately absent: 1 320 addresses load in 21 KB and 0.2 ms from JSON, so a
 * second format there would be code to maintain for no measurable gain.
 *
 * @return array<string,string> Dataset name => JSON file name.
 */
function antispam_compiled_datasets(): array {
	return array( 'disposable-domains' => 'disposable-domains.json' );
}

/**
 * Reads the entries of one JSON dataset.
 *
 * @param string $path Absolute path.
 * @return list<string>
 */
function antispam_compiled_entries( string $path ): array {
	$raw = \is_readable( $path ) ? \file_get_contents( $path ) : false;

	if ( false === $raw ) {
		antispam_dataset_bail( \sprintf( 'FAIL: cannot read %s', \basename( $path ) ), 1 );
	}

	$decoded = \json_decode( $raw, true );

	if ( ! \is_array( $decoded ) || ! isset( $decoded['entries'] ) || ! \is_array( $decoded['entries'] ) ) {
		antispam_dataset_bail( \sprintf( 'FAIL: %s has no entries[] array', \basename( $path ) ), 1 );
	}

	$entries = array();

	foreach ( $decoded['entries'] as $entry ) {
		if ( \is_string( $entry ) && '' !== $entry ) {
			$entries[] = $entry;
		}
	}

	return $entries;
}

$check_mode = \in_array( '--check', (array) ( $_SERVER['argv'] ?? array() ), true );
$problems   = array();
$written    = 0;

foreach ( antispam_compiled_datasets() as $name => $json ) {
	$source  = DATASET_ROOT . '/' . $json;
	$entries = antispam_compiled_entries( $source );
	$packed  = PackedDataset::compile( $entries );

	foreach ( array(
		'bloom' => $packed['bloom'],
		'idx'   => $packed['idx'],
	) as $extension => $body ) {
		$target = DATASET_ROOT . '/' . $name . '.' . $extension;

		if ( $check_mode ) {
			$current = \is_readable( $target ) ? (string) \file_get_contents( $target ) : '';

			if ( $current !== $body ) {
				$problems[] = $name . '.' . $extension . ' is stale';
			}

			continue;
		}

		if ( false === \file_put_contents( $target, $body ) ) {
			antispam_dataset_bail( \sprintf( 'FAIL: cannot write %s', \basename( $target ) ), 1 );
		}

		++$written;
	}
}

if ( $check_mode ) {
	if ( array() !== $problems ) {
		antispam_dataset_bail( 'FAIL: compiled artifacts are stale — run `composer dataset:compile`:' . \PHP_EOL . '  ' . \implode( \PHP_EOL . '  ', $problems ), 1 );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite( \STDOUT, \sprintf( 'compiled artifacts up to date (%d dataset(s))%s', \count( antispam_compiled_datasets() ), \PHP_EOL ) );
	exit( 0 );
}

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
\fwrite( \STDOUT, \sprintf( 'compiled: %d file(s) written to datasets/%s', $written, \PHP_EOL ) );
exit( 0 );
