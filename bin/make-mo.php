#!/usr/bin/env php
<?php
/**
 * Compiles a `.po` catalogue into a `.mo` binary — without WP-CLI, deterministically (ADR-110).
 *
 * Usage:
 *   php bin/make-mo.php languages/lean-antispam-uk.po        # writes …-uk.mo next to it
 *   php bin/make-mo.php --check languages/*.po               # fails if any .mo is stale
 *
 * Why this exists: translations are shipped as binaries, the toolchain has no WP-CLI, and a `.mo` that
 * silently lags behind its `.po` is exactly the kind of bug nobody sees until a translator asks why
 * their fix does not show. The output depends on the input only — same `.po`, same bytes — so CI can
 * compare instead of trusting a developer's machine.
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

namespace AntiSpam\Bin;

/**
 * Reads the entries of a `.po` file.
 *
 * @param string $path File.
 * @return array<string,string> msgid => msgstr, header included.
 */
function antispam_po_entries( string $path ): array {
	$raw = \file_get_contents( $path );

	if ( false === $raw ) {
		\fwrite( \STDERR, 'cannot read ' . $path . \PHP_EOL );
		exit( 1 );
	}

	$entries = array();
	$current = null;
	$field   = '';
	$skip    = false;
	// Not `\R`: in byte mode that also matches NEL (0x85), which is the second byte of Cyrillic
	// letters (U+0445 is 0xD1 0x85) — and a catalogue split mid-character is exactly the corruption this
	// tool exists to prevent.
	$lines = \preg_split( '/\r\n|\r|\n/', $raw );

	if ( ! \is_array( $lines ) ) {
		$lines = array();
	}

	foreach ( $lines as $line ) {
		$line = \rtrim( $line );

		if ( '' === $line ) {
			$current = null;
			$skip    = false;

			continue;
		}

		// Obsolete and fuzzy entries are not part of the compiled catalogue.
		if ( \str_starts_with( $line, '#~' ) || \str_starts_with( $line, '#, fuzzy' ) ) {
			$skip = true;

			continue;
		}

		if ( \str_starts_with( $line, '#' ) ) {
			continue;
		}

		if ( \str_starts_with( $line, 'msgid "' ) ) {
			$field = 'id';

			if ( ! $skip ) {
				$current             = antispam_po_unquote( $line );
				$entries[ $current ] = '';
			}

			continue;
		}

		if ( \str_starts_with( $line, 'msgstr "' ) ) {
			$field = 'str';

			if ( ! $skip && null !== $current ) {
				$entries[ $current ] = antispam_po_unquote( $line );
			}

			continue;
		}

		if ( \str_starts_with( $line, '"' ) && ! $skip && null !== $current ) {
			if ( 'str' === $field ) {
				$entries[ $current ] .= antispam_po_unquote( $line );
			} else {
				$moved = antispam_po_unquote( $line );
				$value = $entries[ $current ];
				unset( $entries[ $current ] );

				$current .= $moved;

				$entries[ $current ] = $value;
			}
		}
	}

	return $entries;
}

/**
 * Unquotes one `.po` line, keeping the escape sequences gettext uses.
 *
 * @param string $line Line beginning with `msgid "`/`msgstr "` or a bare quoted continuation.
 * @return string
 */
function antispam_po_unquote( string $line ): string {
	$start = \strpos( $line, '"' );
	$text  = false === $start ? '' : \substr( $line, $start + 1 );

	if ( \str_ends_with( $text, '"' ) ) {
		$text = \substr( $text, 0, -1 );
	}

	return \strtr(
		$text,
		array(
			'\\n'  => "\n",
			'\\t'  => "\t",
			'\\"'  => '"',
			'\\\\' => '\\',
		)
	);
}

/**
 * Builds the `.mo` bytes for a catalogue.
 *
 * Sorted by msgid with `strcmp`, as gettext requires, and with no timestamps anywhere: the artefact is
 * a pure function of the catalogue (ADR-110).
 *
 * @param array<string,string> $entries msgid => msgstr.
 * @return string
 */
function antispam_mo_bytes( array $entries ): string {
	// The header entry must come first; without it gettext cannot learn the charset.
	if ( ! isset( $entries[''] ) ) {
		$entries[''] = "Content-Type: text/plain; charset=UTF-8\n";
	}

	$ids = \array_keys( $entries );
	\usort( $ids, 'strcmp' );

	$count      = \count( $ids );
	$originals  = '';
	$translated = '';
	$table      = array();

	foreach ( $ids as $id ) {
		$value        = $entries[ $id ];
		$table[ $id ] = array( \strlen( $id ), \strlen( $value ) );
		$originals   .= $id . "\0";
		$translated  .= $value . "\0";
	}

	$header_size = 28;
	$orig_table  = $header_size;
	$trans_table = $orig_table + 8 * $count;
	$hash_table  = $trans_table + 8 * $count;
	$data_start  = $hash_table;

	$orig_offsets = array();
	$offset       = $data_start;
	$cursor       = 0;

	foreach ( $ids as $id ) {
		$orig_offsets[ $id ] = $offset + $cursor;
		$cursor             += $table[ $id ][0] + 1;
	}

	$trans_offsets = array();
	$cursor        = 0;

	foreach ( $ids as $id ) {
		$trans_offsets[ $id ] = $offset + \strlen( $originals ) + $cursor;
		$cursor              += $table[ $id ][1] + 1;
	}

	$mo = \pack( 'V7', 0x950412de, 0, $count, $orig_table, $trans_table, 0, $hash_table );

	foreach ( $ids as $id ) {
		$mo .= \pack( 'V2', $table[ $id ][0], $orig_offsets[ $id ] );
	}

	foreach ( $ids as $id ) {
		$mo .= \pack( 'V2', $table[ $id ][1], $trans_offsets[ $id ] );
	}

	return $mo . $originals . $translated;
}

// `$_SERVER['argv']` instead of the bare `$argv`: PHPStan under a PHP 8.5+ runtime cannot see the
// implicit global (docs/PHP-COMPAT-PLAN.md §4), and the superglobal is defined on every line.
$arguments = \array_slice( $_SERVER['argv'] ?? array(), 1 );
$check     = false;
$files     = array();

foreach ( $arguments as $argument ) {
	if ( '--check' === $argument ) {
		$check = true;

		continue;
	}

	$files[] = $argument;
}

if ( array() === $files ) {
	\fwrite( \STDERR, 'usage: php bin/make-mo.php [--check] languages/lean-antispam-<locale>.po ...' . \PHP_EOL );
	exit( 1 );
}

$stale = array();

foreach ( $files as $file ) {
	if ( ! \is_file( $file ) ) {
		\fwrite( \STDERR, 'skipped (not a file): ' . $file . \PHP_EOL );

		continue;
	}

	$mo    = \preg_replace( '/\.po$/', '.mo', $file );
	$mo    = \is_string( $mo ) ? $mo : $file . '.mo';
	$bytes = antispam_mo_bytes( antispam_po_entries( $file ) );

	if ( $check ) {
		$current = \is_file( $mo ) ? (string) \file_get_contents( $mo ) : '';

		if ( $current !== $bytes ) {
			$stale[] = $mo;
		}

		continue;
	}

	if ( false === \file_put_contents( $mo, $bytes ) ) {
		\fwrite( \STDERR, 'cannot write ' . $mo . \PHP_EOL );
		exit( 1 );
	}

	\fwrite( \STDOUT, 'wrote ' . $mo . ' (' . \strlen( $bytes ) . ' bytes)' . \PHP_EOL );
}

if ( $check && array() !== $stale ) {
	\fwrite( \STDERR, 'stale .mo files (run php bin/make-mo.php): ' . \implode( ', ', $stale ) . \PHP_EOL );
	exit( 1 );
}

if ( $check ) {
	\fwrite( \STDOUT, 'catalogues up to date (' . \count( $files ) . ' file(s))' . \PHP_EOL );
}
