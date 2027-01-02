<?php
/**
 * Refreshes the bundled datasets from upstream lists that are already downloaded (ADR-272, K3).
 *
 * The network stays in CI: this script reads two local files only, so the rewrite is reproducible and
 * testable offline. `generated`, `count` and `entries` change; `schema`, `dataset`, `source` and
 * `license` stay exactly as reviewed. Entries are deduplicated and sorted, so an unchanged upstream
 * produces no diff and no commit.
 *
 * Usage:
 *   php bin/refresh-datasets.php --tor=FILE --mailchecker=FILE [--root=DIR] [--date=YYYY-MM-DD]
 *                                [--readme=FILE] [--check]
 *
 *   --root DIR     dataset directory (default: ./datasets)
 *   --date DATE    value written to `generated` (default: today, UTC)
 *   --readme FILE  rewrite the count the readme states to the refreshed one (F-04/F-05)
 *   --check        write nothing; fail when a dataset would change
 *
 * A source that yields fewer than half of the current entries is refused: a truncated download is not
 * a shorter list, and a two-line failure page would otherwise wipe the bundled data.
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

namespace AntiSpam\Bin;

const DATASET_ROOT = __DIR__ . '/../datasets';
const TOR_FILE     = 'tor-exit-nodes.json';
const DOMAIN_FILE  = 'disposable-domains.json';

/**
 * Exits with a message on STDERR.
 *
 * @param string $message Message.
 * @param int    $code    Exit code.
 * @return never
 */
function antispam_refresh_bail( string $message, int $code ): never {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite( \STDERR, $message . \PHP_EOL );
	exit( $code );
}

/**
 * Reads a `--flag=value` argument.
 *
 * @param string $name Flag name without dashes.
 * @return string|null Value, or null when the flag is absent.
 */
function antispam_refresh_flag( string $name ): ?string {
	$prefix = '--' . $name . '=';

	foreach ( (array) ( $_SERVER['argv'] ?? array() ) as $argument ) {
		if ( \is_string( $argument ) && \str_starts_with( $argument, $prefix ) ) {
			return \substr( $argument, \strlen( $prefix ) );
		}
	}

	return null;
}

/**
 * Splits a downloaded list into trimmed, non-empty lines.
 *
 * @param string $path  File path.
 * @param string $label Human-readable name for failures.
 * @return list<string>
 */
function antispam_refresh_lines( string $path, string $label ): array {
	$raw = \is_readable( $path ) ? \file_get_contents( $path ) : false;

	if ( false === $raw ) {
		antispam_refresh_bail( \sprintf( 'FAIL: cannot read the %s source: %s', $label, $path ), 1 );
	}

	$lines = \preg_split( '/\r\n|\r|\n/', $raw );

	if ( ! \is_array( $lines ) ) {
		antispam_refresh_bail( \sprintf( 'FAIL: cannot split the %s source into lines', $label ), 1 );
	}

	return \array_values( \array_filter( \array_map( '\trim', $lines ), static fn( string $line ): bool => '' !== $line ) );
}

/**
 * Turns a torbulkexitlist download into sorted, unique, valid IPv4 addresses.
 *
 * @param string $path Download path.
 * @return list<string>
 */
function antispam_refresh_tor( string $path ): array {
	$entries = array();

	foreach ( antispam_refresh_lines( $path, 'Tor exit list' ) as $line ) {
		if ( 1 === \preg_match( '/^(\d{1,3}\.){3}\d{1,3}$/', $line ) ) {
			$entries[ $line ] = true;
		}
	}

	$list = \array_keys( $entries );
	\sort( $list, \SORT_STRING );

	return $list;
}

/**
 * Turns a mailchecker `list.txt` download into sorted, unique, lower-case domains.
 *
 * Comments (`# …`), blank lines and anything without a dot are dropped: the file is consumed by
 * humans and bots alike, and a comment line in the list would be a bogus domain nobody can register.
 *
 * @param string $path Download path.
 * @return list<string>
 */
function antispam_refresh_domains( string $path ): array {
	$entries = array();

	foreach ( antispam_refresh_lines( $path, 'mailchecker list' ) as $line ) {
		$line = \strtolower( $line );

		if ( \str_starts_with( $line, '#' ) || ! \str_contains( $line, '.' ) || 1 === \preg_match( '/\s/', $line ) ) {
			continue;
		}

		$entries[ $line ] = true;
	}

	$list = \array_keys( $entries );
	\sort( $list, \SORT_STRING );

	return $list;
}

/**
 * Rewrites one dataset file, or fails in `--check` mode when it would change.
 *
 * @param string       $root   Dataset directory.
 * @param string       $file   Dataset file name.
 * @param list<string> $entries New entries.
 * @param string       $date   Value for `generated`.
 * @param bool         $check  Whether to write nothing.
 * @param string|null  $readme Readme to cross-check counts against.
 * @return void
 */
function antispam_refresh_write( string $root, string $file, array $entries, string $date, bool $check, ?string $readme ): void {
	$path = $root . '/' . $file;
	$raw  = \is_readable( $path ) ? \file_get_contents( $path ) : false;

	if ( false === $raw ) {
		antispam_refresh_bail( \sprintf( 'FAIL: cannot read %s', $file ), 1 );
	}

	$decoded = \json_decode( $raw, true );

	if ( ! \is_array( $decoded ) || ! isset( $decoded['entries'] ) || ! \is_array( $decoded['entries'] ) ) {
		antispam_refresh_bail( \sprintf( 'FAIL: %s has no entries[] array', $file ), 1 );
	}

	$old_count = \count( $decoded['entries'] );

	if ( \count( $entries ) < \intdiv( $old_count, 2 ) ) {
		antispam_refresh_bail(
			\sprintf( 'FAIL: %s source yielded %d entries, half of the bundled %d — a truncated download is not a shorter list', $file, \count( $entries ), $old_count ),
			1
		);
	}

	$fresh = array(
		'schema'    => $decoded['schema'] ?? 1,
		'dataset'   => $decoded['dataset'] ?? '',
		'generated' => $date,
		'source'    => $decoded['source'] ?? '',
		'license'   => $decoded['license'] ?? '',
		'count'     => \count( $entries ),
		'entries'   => $entries,
	);

	$body = \json_encode( $fresh, \JSON_UNESCAPED_SLASHES | \JSON_UNESCAPED_UNICODE );

	if ( ! \is_string( $body ) ) {
		antispam_refresh_bail( \sprintf( 'FAIL: cannot encode %s', $file ), 1 );
	}

	if ( $check ) {
		if ( $body . "\n" !== $raw ) {
			antispam_refresh_bail( \sprintf( 'FAIL: %s is stale — run `php bin/refresh-datasets.php --tor=… --mailchecker=…`', $file ), 1 );
		}

		return;
	}

	if ( false === \file_put_contents( $path, $body . "\n" ) ) {
		antispam_refresh_bail( \sprintf( 'FAIL: cannot write %s', $file ), 1 );
	}

	// After the data, never before: a failed JSON write must not leave the readme advertising a count
	// that is not in the tree.
	antispam_refresh_readme( $readme, $file, $old_count, \count( $entries ) );
}

/**
 * Keeps the readme's count in step with the list it advertises (F-04/F-05, ADR-278).
 *
 * A daily refresh commits the data; a marketing count still stating the old size would be a lie in
 * the same commit, so the number is rewritten in place — the workflow's commit carries both. Only a
 * count the readme already states is touched, and an unwritable file fails the run.
 *
 * @param string|null $readme    Readme path, or null to skip.
 * @param string      $file      Dataset file being refreshed.
 * @param int         $old_count Bundled count.
 * @param int         $new_count Refreshed count.
 * @return void
 */
function antispam_refresh_readme( ?string $readme, string $file, int $old_count, int $new_count ): void {
	if ( null === $readme || $old_count === $new_count ) {
		return;
	}

	$text = \is_readable( $readme ) ? \file_get_contents( $readme ) : false;

	if ( false === $text ) {
		antispam_refresh_bail( \sprintf( 'FAIL: cannot read %s', $readme ), 1 );
	}

	$old = \number_format( $old_count, 0, '.', ' ' );
	$new = \number_format( $new_count, 0, '.', ' ' );

	if ( ! \str_contains( $text, $old ) ) {
		return;
	}

	if ( false === \file_put_contents( $readme, \str_replace( $old, $new, $text ) ) ) {
		antispam_refresh_bail( \sprintf( 'FAIL: cannot write %s', $readme ), 1 );
	}

	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
	\fwrite( \STDERR, \sprintf( 'readme: %s → %s (%s)%s', $old, $new, $file, \PHP_EOL ) );
}

$root   = antispam_refresh_flag( 'root' ) ?? DATASET_ROOT;
$date   = antispam_refresh_flag( 'date' ) ?? \gmdate( 'Y-m-d' );
$readme = antispam_refresh_flag( 'readme' );
$check  = \in_array( '--check', (array) ( $_SERVER['argv'] ?? array() ), true );
$tor    = antispam_refresh_flag( 'tor' );
$mc     = antispam_refresh_flag( 'mailchecker' );

if ( null === $tor || null === $mc ) {
	antispam_refresh_bail( 'FAIL: both --tor=FILE and --mailchecker=FILE are required (download them first — the network is CI\'s job)', 1 );
}

if ( 1 !== \preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) ) {
	antispam_refresh_bail( \sprintf( 'FAIL: --date must be YYYY-MM-DD, got %s', $date ), 1 );
}

$tor_list    = antispam_refresh_tor( $tor );
$domain_list = antispam_refresh_domains( $mc );

antispam_refresh_write( $root, TOR_FILE, $tor_list, $date, $check, $readme );
antispam_refresh_write( $root, DOMAIN_FILE, $domain_list, $date, $check, $readme );

// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite
\fwrite(
	\STDOUT,
	\sprintf(
		'datasets: %d tor exit nodes, %d disposable domains%s%s',
		\count( $tor_list ),
		\count( $domain_list ),
		$check ? ' (up to date)' : ' → datasets/',
		\PHP_EOL
	)
);
exit( 0 );
