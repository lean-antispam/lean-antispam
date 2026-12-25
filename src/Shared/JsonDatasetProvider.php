<?php
/**
 * Hash-pinned JSON dataset loader (ADR-001, T9.4, T9.5).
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

/**
 * A dataset is applied only when its sha256 matches `datasets/manifest.json`; otherwise the
 * previous known-good version stays active and the failure is recorded for the adapter to log.
 */
final class JsonDatasetProvider implements DatasetProviderInterface {

	/**
	 * Loaded index per dataset: kind => [value => true].
	 *
	 * @var array<string, array<string, array<string, bool>>>
	 */
	private array $index = array();

	/**
	 * Version per dataset.
	 *
	 * @var array<string, DatasetVersion>
	 */
	private array $versions = array();

	/**
	 * Last failure, if any.
	 *
	 * @var Failure|null
	 */
	private ?Failure $failure = null;

	/**
	 * Builds the provider.
	 *
	 * @param array<string,string> $files Dataset id => absolute JSON path.
	 * @param string               $manifestPath Absolute path to manifest.json.
	 */
	public function __construct(
		private readonly array $files,
		private readonly string $manifestPath
	) {
	}

	/**
	 * Version of the loaded dataset, or a placeholder when nothing could be loaded.
	 *
	 * @param DatasetId $id Dataset.
	 * @return DatasetVersion
	 */
	public function version( DatasetId $id ): DatasetVersion {
		$this->load( $id );

		return $this->versions[ $id->value() ] ?? DatasetVersion::fromString( 'empty' );
	}

	/**
	 * Membership test.
	 *
	 * @param DatasetId $id Dataset.
	 * @param Subject   $subject Subject.
	 * @return bool
	 */
	public function has( DatasetId $id, Subject $subject ): bool {
		$this->load( $id );

		$index = $this->index[ $id->value() ][ $subject->kind() ] ?? array();

		return isset( $index[ $subject->value() ] );
	}

	/**
	 * All entries of one kind, or of all kinds when they are mixed.
	 *
	 * @param DatasetId $id Dataset.
	 * @return iterable<string>
	 */
	public function entries( DatasetId $id ): iterable {
		$this->load( $id );

		foreach ( $this->index[ $id->value() ] ?? array() as $values ) {
			foreach ( \array_keys( $values ) as $value ) {
				yield $value;
			}
		}
	}

	/**
	 * Whether the last load degraded to a previous version or to empty data.
	 *
	 * @return bool
	 */
	public function isDegraded(): bool {
		return null !== $this->failure;
	}

	/**
	 * Failure recorded by the last load attempt, if any.
	 *
	 * @return Failure|null
	 */
	public function failure(): ?Failure {
		return $this->failure;
	}

	/**
	 * Loads and verifies a dataset once.
	 *
	 * @param DatasetId $id Dataset.
	 * @return void
	 */
	private function load( DatasetId $id ): void {
		$key = $id->value();

		if ( isset( $this->versions[ $key ] ) ) {
			return;
		}

		$path = $this->files[ $key ] ?? null;

		if ( null === $path || ! \is_readable( $path ) ) {
			$this->failure = new Failure( 'dataset.missing', $key );

			return;
		}

		$raw = \file_get_contents( $path );

		if ( false === $raw ) {
			$this->failure = new Failure( 'dataset.unreadable', $key );

			return;
		}

		$expected = $this->expectedHash( \basename( $path ) );

		if ( null === $expected ) {
			$this->failure = new Failure( 'dataset.unpinned', $key );

			return;
		}

		if ( ! \hash_equals( $expected, \hash( 'sha256', $raw ) ) ) {
			$this->failure = new Failure( 'dataset.hash_mismatch', $key );

			return;
		}

		$decoded = \json_decode( $raw, true );

		if ( ! \is_array( $decoded ) || ! isset( $decoded['entries'] ) || ! \is_array( $decoded['entries'] ) ) {
			$this->failure = new Failure( 'dataset.corrupt', $key );

			return;
		}

		$kind  = $this->kindFor( $key );
		$index = array( $kind => array() );

		foreach ( $decoded['entries'] as $entry ) {
			if ( \is_string( $entry ) && '' !== $entry ) {
				$index[ $kind ][ $entry ] = true;
			}
		}

		$this->index[ $key ]    = $index;
		$this->versions[ $key ] = DatasetVersion::fromString( \substr( $expected, 0, 16 ) );
	}

	/**
	 * Dataset subject kind, derived from the dataset id.
	 *
	 * @param string $id Dataset id.
	 * @return string
	 */
	private function kindFor( string $id ): string {
		return \str_contains( $id, 'tor' ) ? Subject::KIND_IP : Subject::KIND_DOMAIN;
	}

	/**
	 * Expected sha256 from the manifest.
	 *
	 * @param string $fileName Manifest entry name.
	 * @return string|null
	 */
	private function expectedHash( string $fileName ): ?string {
		if ( ! \is_readable( $this->manifestPath ) ) {
			return null;
		}

		$raw = \file_get_contents( $this->manifestPath );

		if ( false === $raw ) {
			return null;
		}

		$manifest = \json_decode( $raw, true );

		if ( ! \is_array( $manifest ) || ! isset( $manifest['datasets'] ) || ! \is_array( $manifest['datasets'] ) ) {
			return null;
		}

		$entry = $manifest['datasets'][ $fileName ] ?? null;

		return \is_array( $entry ) && isset( $entry['sha256'] ) && \is_string( $entry['sha256'] ) ? $entry['sha256'] : null;
	}
}
