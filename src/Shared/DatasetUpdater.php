<?php
/**
 * Applies dataset updates with hash verification, an atomic swap and a rollback copy (ADR-001).
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.WP.AlternativeFunctions.unlink_unlink,WordPress.WP.AlternativeFunctions.rename_rename
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
// phpcs:disable PluginCheck.Security.DirectDB -- no database access here.
// Shared/ is platform-agnostic by design (ADR-018): WordPress file APIs belong to the adapters.

namespace AntiSpam\Shared;

use AntiSpam\Core\Domain\DatasetVersion;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\RevocationList;
use AntiSpam\Core\Support\Result;

/**
 * Rules: verify first, never leave a half-written file, keep the previous version for rollback,
 * and refresh the manifest so `JsonDatasetProvider` keeps verifying what is actually on disk.
 */
final class DatasetUpdater {

	/**
	 * Builds the updater.
	 *
	 * @param string $datasetsDir Absolute directory holding the dataset files.
	 * @param string $manifestPath Absolute path of manifest.json.
	 */
	public function __construct(
		private readonly string $datasetsDir,
		private readonly string $manifestPath
	) {
	}

	/**
	 * Applies one dataset payload.
	 *
	 * @param string $fileName File name inside the datasets directory, e.g. "tor-exit-nodes.json".
	 * @param string $payload Raw JSON payload.
	 * @param string $expectedSha256 Expected lowercase sha256.
	 * @return Result<DatasetVersion> Successful value is a version; failures carry a Failure.
	 */
	public function apply( string $fileName, string $payload, string $expectedSha256 ): Result {
		if ( 1 !== \preg_match( '/^[a-z0-9][a-z0-9.-]{1,63}\.json$/', $fileName ) ) {
			return Result::err( new Failure( 'dataset.invalid_name', $fileName ) );
		}

		if ( ! \hash_equals( \strtolower( $expectedSha256 ), \hash( 'sha256', $payload ) ) ) {
			return Result::err( new Failure( 'dataset.hash_mismatch', $fileName ) );
		}

		$decoded = \json_decode( $payload, true );

		if ( ! \is_array( $decoded ) || ! isset( $decoded['entries'] ) || ! \is_array( $decoded['entries'] ) || array() === $decoded['entries'] ) {
			return Result::err( new Failure( 'dataset.corrupt', $fileName ) );
		}

		$target = $this->datasetsDir . '/' . $fileName;
		$temp   = $target . '.new';

		if ( false === \file_put_contents( $temp, $payload ) ) {
			return Result::err( new Failure( 'dataset.unwritable', $fileName ) );
		}

		if ( \is_file( $target ) && false === \copy( $target, $target . '.previous' ) ) {
			\unlink( $temp );

			return Result::err( new Failure( 'dataset.rollback_copy_failed', $fileName ) );
		}

		if ( false === \rename( $temp, $target ) ) {
			\unlink( $temp );

			return Result::err( new Failure( 'dataset.swap_failed', $fileName ) );
		}

		$this->writeManifestEntry( $fileName, $expectedSha256, \strlen( $payload ) );

		return Result::ok( DatasetVersion::fromString( \substr( \strtolower( $expectedSha256 ), 0, 16 ) ) );
	}

	/**
	 * Applies a vendor-signed revocation list (ADR-074).
	 *
	 * The manifest hash proves the update server published these bytes; the signature proves the
	 * vendor did. Without that second proof, whoever can write to the server could revoke somebody
	 * else's licence and switch their extras off — so this is the only writer that accepts a
	 * downloaded revocation list, and it refuses anything it cannot prove.
	 *
	 * @param string $fileName Target name, e.g. "revoked-licenses.downloaded.json".
	 * @param string $payload Exact published bytes.
	 * @param string $signature Detached base64url Ed25519 signature.
	 * @param string $publicKey base64url public key the build trusts.
	 * @return Result<RevocationList> Successful value is the accepted list.
	 */
	public function applySigned( string $fileName, string $payload, string $signature, string $publicKey ): Result {
		if ( 1 !== \preg_match( '/^[a-z0-9][a-z0-9.-]{1,63}\.json$/', $fileName ) ) {
			return Result::err( new Failure( 'dataset.invalid_name', $fileName ) );
		}

		$list = ( new SignedRevocationList( $publicKey ) )->verify( $payload, $signature );

		if ( null === $list ) {
			return Result::err( new Failure( 'revocation.signature_invalid', $fileName ) );
		}

		if ( $list->sequence() < 1 ) {
			// Without a sequence a replayed list cannot be told from a fresh one, so it is not accepted.
			return Result::err( new Failure( 'revocation.unsequenced', $fileName ) );
		}

		$target = $this->datasetsDir . '/' . $fileName;

		if ( $list->sequence() <= SignedRevocationList::acceptedSequence( $target . '.state' ) ) {
			// Validly signed but older than what this site already accepted: a replay.
			return Result::err( new Failure( 'revocation.replayed', $fileName ) );
		}

		if ( ! $this->replace( $target, $payload, true ) ) {
			return Result::err( new Failure( 'dataset.unwritable', $fileName ) );
		}

		$this->replace( $target . '.sig', \trim( $signature ) . "\n" );
		$this->replace( $target . '.state', (string) \json_encode( array( 'sequence' => $list->sequence() ) ) );

		return Result::ok( $list );
	}

	/**
	 * Temp file → atomic rename, optionally keeping the previous version for rollback.
	 *
	 * @param string $path Target path.
	 * @param string $body Contents.
	 * @param bool   $keepPrevious Whether to copy the current file to `.previous` first.
	 * @return bool
	 */
	private function replace( string $path, string $body, bool $keepPrevious = false ): bool {
		$temp = $path . '.new';

		if ( false === \file_put_contents( $temp, $body ) ) {
			return false;
		}

		if ( $keepPrevious && \is_file( $path ) && false === \copy( $path, $path . '.previous' ) ) {
			\unlink( $temp );

			return false;
		}

		if ( false === \rename( $temp, $path ) ) {
			\unlink( $temp );

			return false;
		}

		return true;
	}

	/**
	 * Restores the previous version of a dataset.
	 *
	 * @param string $fileName File name inside the datasets directory.
	 * @return Result<DatasetVersion> Successful value is a version.
	 */
	public function rollback( string $fileName ): Result {
		$target   = $this->datasetsDir . '/' . $fileName;
		$previous = $target . '.previous';

		if ( ! \is_file( $previous ) ) {
			return Result::err( new Failure( 'dataset.no_previous', $fileName ) );
		}

		$payload = \file_get_contents( $previous );

		if ( false === $payload || false === \rename( $previous, $target ) ) {
			return Result::err( new Failure( 'dataset.rollback_failed', $fileName ) );
		}

		$this->writeManifestEntry( $fileName, \hash( 'sha256', $payload ), \strlen( $payload ) );

		return Result::ok( DatasetVersion::fromString( \substr( \hash( 'sha256', $payload ), 0, 16 ) ) );
	}

	/**
	 * Whether a rollback copy exists for the file.
	 *
	 * @param string $fileName File name inside the datasets directory.
	 * @return bool
	 */
	public function hasRollback( string $fileName ): bool {
		return \is_file( $this->datasetsDir . '/' . $fileName . '.previous' );
	}

	/**
	 * Rewrites one manifest entry, keeping every other entry intact.
	 *
	 * @param string $fileName File name.
	 * @param string $sha256 Hash of the applied payload.
	 * @param int    $bytes Payload size.
	 * @return void
	 */
	private function writeManifestEntry( string $fileName, string $sha256, int $bytes ): void {
		$manifest = array(
			'schema'   => 1,
			'datasets' => array(),
		);

		if ( \is_readable( $this->manifestPath ) ) {
			$raw      = \file_get_contents( $this->manifestPath );
			$decoded  = false === $raw ? null : \json_decode( $raw, true );
			$manifest = \is_array( $decoded ) && isset( $decoded['datasets'] ) && \is_array( $decoded['datasets'] )
				? $decoded
				: $manifest;
		}

		$manifest['datasets'][ $fileName ] = array(
			'sha256' => \strtolower( $sha256 ),
			'bytes'  => $bytes,
		);

		\ksort( $manifest['datasets'] );

		$encoded = \json_encode( $manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES );

		if ( \is_string( $encoded ) ) {
			\file_put_contents( $this->manifestPath, $encoded . "\n" );
		}
	}
}
