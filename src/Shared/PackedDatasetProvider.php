<?php
/**
 * Packed dataset provider: compiled artifacts first, JSON as the fallback that never goes away (ADR-090).
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use AntiSpam\Core\Contract\DatasetProviderInterface;
use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\DatasetVersion;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\Subject;
use InvalidArgumentException;

/**
 * Two artifacts per dataset, 518 KB instead of a 977 KB decode that costs 8.5 MB of memory: the Bloom
 * gate answers "not in the list" for almost every visitor without reading the index at all.
 *
 * The JSON provider stays wired underneath and answers whenever the compiled files are missing, stale
 * or corrupt — an old install whose update replaced the JSON, a build without the compiler, a truncated
 * file. That fallback is not politeness: "not in the list" is an *allow*, so the failure mode has to be
 * the slow correct answer, never a fast wrong one (T9.4, T9.5).
 */
final class PackedDatasetProvider implements DatasetProviderInterface {

	/**
	 * Opened artifacts per dataset id.
	 *
	 * @var array<string, PackedDataset>
	 */
	private array $opened = array();

	/**
	 * Datasets that fell back to JSON, so a second lookup does not retry the disk.
	 *
	 * @var array<string, bool>
	 */
	private array $fellBack = array();

	/**
	 * First failure, if any.
	 *
	 * @var Failure|null
	 */
	private ?Failure $failure = null;

	/**
	 * Manifest entries, read once.
	 *
	 * @var array<string, array{sha256:string,bytes:int}>|null
	 */
	private ?array $manifest = null;

	/**
	 * Builds the provider.
	 *
	 * @param array<string, array<string,string>> $artifacts Dataset id => artifact paths.
	 * @param JsonDatasetProvider                 $fallback JSON provider, the source of truth.
	 * @param string                              $manifestPath Absolute path to manifest.json.
	 * @param DatasetStampInterface|null          $stamp Remembers which files were already hashed.
	 * @param ArtifactCacheInterface|null         $cache Object cache for artifact bytes.
	 */
	public function __construct(
		private readonly array $artifacts,
		private readonly JsonDatasetProvider $fallback,
		private readonly string $manifestPath,
		private readonly ?DatasetStampInterface $stamp = null,
		private readonly ?ArtifactCacheInterface $cache = null
	) {
	}

	/**
	 * Version of the loaded dataset, or the JSON provider's answer when compiled files are unusable.
	 *
	 * @param DatasetId $id Dataset.
	 * @return DatasetVersion
	 */
	public function version( DatasetId $id ): DatasetVersion {
		$packed = $this->packed( $id->value() );

		if ( null === $packed ) {
			return $this->fallback->version( $id );
		}

		$name = \basename( $this->artifacts[ $id->value() ]['bloom'] ?? '' );

		return DatasetVersion::fromString( \substr( $this->expectedHash( $name ) ?? 'compiled', 0, 16 ) );
	}

	/**
	 * Membership test.
	 *
	 * @param DatasetId $id Dataset.
	 * @param Subject   $subject Subject.
	 * @return bool
	 */
	public function has( DatasetId $id, Subject $subject ): bool {
		$packed = $this->packed( $id->value() );

		if ( null === $packed ) {
			return $this->fallback->has( $id, $subject );
		}

		return $packed->contains( $subject->value() );
	}

	/**
	 * All entries — read from the JSON, which is the source of truth and the only place they exist.
	 *
	 * @param DatasetId $id Dataset.
	 * @return iterable<string>
	 */
	public function entries( DatasetId $id ): iterable {
		return $this->fallback->entries( $id );
	}

	/**
	 * Whether anything degraded: this provider's own failure or the JSON provider's.
	 *
	 * Falling back to JSON is *not* degradation on its own — it is the supported path for a build that
	 * ships no compiled artifacts.
	 *
	 * @return bool
	 */
	public function isDegraded(): bool {
		return null !== $this->failure || $this->fallback->isDegraded();
	}

	/**
	 * First failure recorded, if any.
	 *
	 * @return Failure|null
	 */
	public function failure(): ?Failure {
		return $this->failure ?? $this->fallback->failure();
	}

	/**
	 * Opens (once) the compiled artifacts of one dataset, or records why it could not.
	 *
	 * @param string $key Dataset id.
	 * @return PackedDataset|null Null when JSON must answer.
	 */
	private function packed( string $key ): ?PackedDataset {
		if ( isset( $this->opened[ $key ] ) ) {
			return $this->opened[ $key ];
		}

		if ( isset( $this->fellBack[ $key ] ) ) {
			return null;
		}

		$paths = $this->artifacts[ $key ] ?? null;

		if ( ! \is_array( $paths ) || ! isset( $paths['bloom'], $paths['idx'] ) || '' === $paths['bloom'] || '' === $paths['idx'] ) {
			$this->fellBack[ $key ] = true;

			return null;
		}

		$bloom = $this->read( $paths['bloom'] );
		$index = $this->read( $paths['idx'] );

		if ( null === $bloom || null === $index ) {
			$this->fellBack[ $key ] = true;

			return null;
		}

		try {
			$this->opened[ $key ] = PackedDataset::open( $bloom, $index );
		} catch ( InvalidArgumentException $error ) {
			$this->record( new Failure( 'dataset.corrupt', $key . ': ' . $error->getMessage() ) );
			$this->fellBack[ $key ] = true;

			return null;
		}

		return $this->opened[ $key ];
	}

	/**
	 * Reads one artifact, after checking it against the manifest.
	 *
	 * @param string $path Absolute path.
	 * @return string|null Null when the file is missing, unpinned, unreadable or does not match.
	 */
	private function read( string $path ): ?string {
		$name = \basename( $path );

		if ( ! \is_readable( $path ) ) {
			// A build without the compiler is not an error: the JSON answers, exactly as it did in 1.2.
			return null;
		}

		$expected = $this->expectedHash( $name );

		if ( null === $expected ) {
			$this->record( new Failure( 'dataset.unpinned', $name ) );

			return null;
		}

		// The key carries the manifest hash, so bytes stored for one version can never answer for another.
		$key    = $name . ':' . \substr( $expected, 0, 16 );
		$cached = $this->cache?->get( $key );

		if ( \is_string( $cached ) && '' !== $cached ) {
			return $cached;
		}

		$raw = \file_get_contents( $path );

		if ( false === $raw ) {
			$this->record( new Failure( 'dataset.unreadable', $name ) );

			return null;
		}

		$modifiedAt = \filemtime( $path );
		$bytes      = \filesize( $path );

		// A stamp that names the manifest hash means these exact bytes were hashed before: at 520 KB of
		// artifacts this is the difference between 5 ms and 0.3 ms per request (ADR-091).
		if (
			null !== $this->stamp
			&& false !== $modifiedAt
			&& false !== $bytes
			&& $expected === $this->stamp->verified( $name, $modifiedAt, $bytes )
		) {
			$this->cache?->put( $key, $raw );

			return $raw;
		}

		if ( ! \hash_equals( $expected, \hash( 'sha256', $raw ) ) ) {
			$this->record( new Failure( 'dataset.hash_mismatch', $name ) );

			return null;
		}

		if ( null !== $this->stamp && false !== $modifiedAt && false !== $bytes ) {
			$this->stamp->remember( $name, $modifiedAt, $bytes, $expected );
		}

		$this->cache?->put( $key, $raw );

		return $raw;
	}

	/**
	 * Remembers the first failure only: the first cause is the one worth logging.
	 *
	 * @param Failure $failure Failure.
	 * @return void
	 */
	private function record( Failure $failure ): void {
		$this->failure ??= $failure;
	}

	/**
	 * Pinned sha256 of one file, or null when the manifest does not name it.
	 *
	 * @param string $fileName File name inside the datasets directory.
	 * @return string|null
	 */
	private function expectedHash( string $fileName ): ?string {
		if ( null === $this->manifest ) {
			$raw     = \is_readable( $this->manifestPath ) ? \file_get_contents( $this->manifestPath ) : false;
			$decoded = false === $raw ? null : \json_decode( $raw, true );
			$clean   = array();

			$entries = \is_array( $decoded ) && isset( $decoded['datasets'] ) && \is_array( $decoded['datasets'] )
				? $decoded['datasets']
				: array();

			foreach ( $entries as $file => $entry ) {
				if ( \is_string( $file ) && \is_array( $entry ) && isset( $entry['sha256'] ) && \is_string( $entry['sha256'] ) ) {
					$clean[ $file ] = array(
						'sha256' => $entry['sha256'],
						'bytes'  => isset( $entry['bytes'] ) && \is_int( $entry['bytes'] ) ? $entry['bytes'] : 0,
					);
				}
			}

			$this->manifest = $clean;
		}

		return $this->manifest[ $fileName ]['sha256'] ?? null;
	}
}
