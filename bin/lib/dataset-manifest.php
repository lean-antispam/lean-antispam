<?php
/**
 * Shared dataset-manifest helpers for `bin/hash-dataset.php` and `bin/publish-datasets.php`.
 *
 * One body builder for two consumers on purpose: the artifact published to the update server and the
 * manifest shipped inside the plugin must stay byte-identical, and a second implementation is exactly
 * how they would drift apart (ADR-073).
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

namespace AntiSpam\Bin;

/**
 * Exit with a message.
 *
 * @param string $message Message.
 * @param int    $code Exit code.
 * @return never
 */
function antispam_dataset_bail( string $message, int $code ): never {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite( \STDERR, $message . \PHP_EOL );
	exit( $code );
}

/**
 * Collects pinned dataset files as `name => [sha256, bytes]`, sorted by name.
 *
 * Two kinds of file are pinned, in one map on purpose (ADR-090): the JSON that is the source of truth,
 * and the compiled `.bloom`/`.idx` artifacts the provider actually loads. Readers already treat this map
 * as "file → sha256 + bytes", so a second section would be a schema bump with nothing behind it — while
 * one map means the publish and reproducibility gates cover the new artifacts without being taught.
 *
 * @param string $dir Directory holding the `.json` datasets and their compiled artifacts.
 * @return array<string, array{sha256:string,bytes:int}>
 */
function antispam_dataset_entries( string $dir ): array {
	$entries = array();

	if ( ! \is_dir( $dir ) ) {
		return $entries;
	}

	$files = \glob( $dir . '/*.json' );

	if ( false === $files ) {
		return $entries;
	}

	foreach ( array( '*.bloom', '*.idx' ) as $pattern ) {
		$compiled = \glob( $dir . '/' . $pattern );

		if ( false !== $compiled ) {
			$files = \array_merge( $files, $compiled );
		}
	}

	\sort( $files );

	foreach ( $files as $file ) {
		$name = \basename( $file );

		if ( 'manifest.json' === $name ) {
			continue;
		}

		$hash = \hash_file( 'sha256', $file );

		$entries[ $name ] = array(
			'sha256' => false === $hash ? '' : $hash,
			'bytes'  => (int) \filesize( $file ),
		);
	}

	return $entries;
}

/**
 * Deterministic manifest body: no timestamps, so re-runs never churn git.
 *
 * @param array<string, array{sha256:string,bytes:int}> $entries Dataset entries.
 * @return string
 */
function antispam_dataset_manifest( array $entries ): string {
	$body = \json_encode(
		array(
			'schema'   => 1,
			'datasets' => $entries,
		),
		\JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES
	);

	if ( ! \is_string( $body ) ) {
		antispam_dataset_bail( 'FAIL: cannot encode manifest.', 1 );
	}

	return $body . "\n";
}
