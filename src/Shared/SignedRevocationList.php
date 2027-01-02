<?php
/**
 * Vendor-signed revocation list: the only form of a downloaded revocation list that may be trusted.
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use AntiSpam\Core\Domain\RevocationList;
use DateTimeImmutable;

/**
 * Why this exists (ADR-074): the manifest that pins dataset hashes arrives over the same channel as
 * the files themselves, so a hash proves "this is what the server published" — not "the vendor
 * published it". For a blocklist that is enough (the worst case is stale data); for revocations it is
 * not, because whoever controls the server would be able to revoke other people's licences.
 *
 * The signature is detached Ed25519 over the **exact bytes** of the payload, verified with the same
 * public key that verifies licence keys: one trust root in the build, no new secret, no phone home.
 * `sequence` is monotonic, so an old — validly signed — list cannot be replayed to un-revoke a key
 * that was refunded meanwhile.
 */
final class SignedRevocationList {

	/**
	 * Detached Ed25519 signature length.
	 */
	public const SIGNATURE_BYTES = 64;

	/**
	 * Ed25519 public key length.
	 */
	public const PUBLIC_KEY_BYTES = 32;

	/**
	 * Builds the verifier.
	 *
	 * @param string $publicKey base64url Ed25519 public key (the one shipped for licence keys).
	 */
	public function __construct( private readonly string $publicKey ) {
	}

	/**
	 * Verifies a signature over the payload and parses the list.
	 *
	 * @param string $payload Exact payload bytes as published.
	 * @param string $signature Detached base64url signature.
	 * @return RevocationList|null Null on any doubt: no sodium, bad encoding, bad signature, bad JSON.
	 */
	public function verify( string $payload, string $signature ): ?RevocationList {
		if ( ! \function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			// No Ed25519 available: nothing can be trusted, which is "unknown", not "revoked".
			return null;
		}

		$public = self::decode( $this->publicKey );
		$bytes  = self::decode( \trim( $signature ) );

		if ( null === $public || self::PUBLIC_KEY_BYTES !== \strlen( $public ) ) {
			return null;
		}

		if ( null === $bytes || self::SIGNATURE_BYTES !== \strlen( $bytes ) ) {
			return null;
		}

		if ( ! \sodium_crypto_sign_verify_detached( $bytes, $payload, $public ) ) {
			return null;
		}

		return self::parse( $payload );
	}

	/**
	 * Sequence this site already accepted, read from the state file the writer keeps.
	 *
	 * @param string $statePath State file next to the downloaded list.
	 * @return int Zero when there is no state yet.
	 */
	public static function acceptedSequence( string $statePath ): int {
		if ( ! \is_readable( $statePath ) ) {
			return 0;
		}

		$decoded = \json_decode( (string) \file_get_contents( $statePath ), true );

		$sequence = \is_array( $decoded ) ? ( $decoded['sequence'] ?? 0 ) : 0;

		return \is_int( $sequence ) ? \max( 0, $sequence ) : 0;
	}

	/**
	 * Parses a revocation payload, signed or not.
	 *
	 * Accepts both shapes on purpose: v1 (`schema`, `updated`, `ids`) is what older builds ship, and
	 * a list a site already has must keep working after an upgrade (ADR-065).
	 *
	 * @param string $payload Raw JSON.
	 * @return RevocationList|null Null when the payload is not a revocation list.
	 */
	public static function parse( string $payload ): ?RevocationList {
		$decoded = \json_decode( $payload, true );

		if ( ! \is_array( $decoded ) || ! isset( $decoded['ids'] ) || ! \is_array( $decoded['ids'] ) ) {
			return null;
		}

		$issued = $decoded['issued_at'] ?? ( $decoded['updated'] ?? null );

		if ( ! \is_string( $issued ) ) {
			return null;
		}

		$date = DateTimeImmutable::createFromFormat( \DateTimeInterface::ATOM, $issued );

		if ( ! $date instanceof DateTimeImmutable ) {
			return null;
		}

		$sequence = $decoded['sequence'] ?? 0;

		return RevocationList::fromEntries( $decoded['ids'], $date, \is_int( $sequence ) ? $sequence : 0 );
	}

	/**
	 * Base64url decode, strict.
	 *
	 * @param string $value Encoded value.
	 * @return string|null Null when it is not base64url.
	 */
	private static function decode( string $value ): ?string {
		if ( '' === $value ) {
			return null;
		}

		$padded  = \strtr( $value, '-_', '+/' );
		$padded .= \str_repeat( '=', ( 4 - \strlen( $padded ) % 4 ) % 4 );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- signature material is binary; base64url is the format the publisher writes.
		$raw = \base64_decode( $padded, true );

		return \is_string( $raw ) ? $raw : null;
	}
}
