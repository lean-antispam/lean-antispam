<?php
/**
 * Stamp of verified dataset files in one non-autoloaded option (ADR-091).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Shared\DatasetStampInterface;

/**
 * One option, written only when a file's size or mtime changed: a per-request write would cost more
 * than the hash it saves, and an autoloaded one would be loaded on every page for nothing.
 *
 * The value is a map of file name → size, mtime and sha256. A tampered file that keeps both size and
 * mtime defeats it — the loader then trusts a stamp it should not. That is acceptable for exactly one
 * reason: this stamp never decides whether a *downloaded* dataset is applied; `DatasetUpdater` hashes
 * what it applies, against the manifest that ships with the plugin.
 */
final class WpDatasetStamp implements DatasetStampInterface {

	/**
	 * Option holding the stamps.
	 */
	public const OPTION = 'antispam_dataset_stamp';

	/**
	 * Recorded sha256 for a file with this size and mtime, or null when it must be hashed again.
	 *
	 * @param string $name File name.
	 * @param int    $modifiedAt File mtime.
	 * @param int    $bytes File size.
	 * @return string|null
	 */
	public function verified( string $name, int $modifiedAt, int $bytes ): ?string {
		$entry = $this->stamps()[ $name ] ?? null;

		if ( ! \is_array( $entry ) ) {
			return null;
		}

		if ( ( $entry['mtime'] ?? -1 ) !== $modifiedAt || ( $entry['bytes'] ?? -1 ) !== $bytes ) {
			return null;
		}

		$hash = $entry['sha256'] ?? null;

		return \is_string( $hash ) && '' !== $hash ? $hash : null;
	}

	/**
	 * Remembers a file that was just verified.
	 *
	 * @param string $name File name.
	 * @param int    $modifiedAt File mtime.
	 * @param int    $bytes File size.
	 * @param string $sha256 Verified hash.
	 * @return void
	 */
	public function remember( string $name, int $modifiedAt, int $bytes, string $sha256 ): void {
		$stamps          = $this->stamps();
		$stamps[ $name ] = array(
			'mtime'  => $modifiedAt,
			'bytes'  => $bytes,
			'sha256' => $sha256,
		);

		\update_option( self::OPTION, $stamps, false );
	}

	/**
	 * Stored stamps, as a map of file name → entry.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function stamps(): array {
		$stored = \get_option( self::OPTION, array() );

		if ( ! \is_array( $stored ) ) {
			return array();
		}

		$clean = array();

		foreach ( $stored as $name => $entry ) {
			if ( \is_string( $name ) && \is_array( $entry ) ) {
				$clean[ $name ] = $entry;
			}
		}

		return $clean;
	}
}
