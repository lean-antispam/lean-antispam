<?php
/**
 * Stamp of a verified dataset file: what was hashed, and when (ADR-091).
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

/**
 * Hashing 520 KB on every request costs 5 ms for a file that changed four times in a year. The stamp
 * remembers "this exact file, at this size and this mtime, hashed to that sha256" so the loader can skip
 * the hash — and forgets it the moment the file is touched, because a stale stamp must never outlive
 * the bytes it describes.
 *
 * Deliberately *not* a security boundary: `DatasetUpdater` verifies every downloaded file against the
 * manifest itself, and the manifest is what ships inside the plugin. The stamp only decides whether the
 * loader has to hash a file it is about to hash anyway.
 */
interface DatasetStampInterface {

	/**
	 * Recorded sha256 for a file with this size and mtime, or null when it must be hashed again.
	 *
	 * @param string $name File name inside the datasets directory.
	 * @param int    $modifiedAt File mtime.
	 * @param int    $bytes File size.
	 * @return string|null
	 */
	public function verified( string $name, int $modifiedAt, int $bytes ): ?string;

	/**
	 * Remembers a file that was just verified.
	 *
	 * @param string $name File name inside the datasets directory.
	 * @param int    $modifiedAt File mtime.
	 * @param int    $bytes File size.
	 * @param string $sha256 Verified hash.
	 * @return void
	 */
	public function remember( string $name, int $modifiedAt, int $bytes, string $sha256 ): void;
}
