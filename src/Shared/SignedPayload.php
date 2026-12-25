<?php
/**
 * Detached Ed25519 signature over a payload the site did not produce (ADR-114).
 *
 * Written for the licensed dataset feed: the vendor signs a published list with the release signing
 * key, and the site checks that signature with the public half it already trusts before any file is
 * replaced. `Shared\SignedRevocationList` does the same job for the revocation list, but it parses a
 * specific document shape (schema + sequence + ids); a dataset payload is just bytes.
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

/**
 * Signature check with no state, no network and no opinion about the document.
 */
final class SignedPayload {

	/**
	 * Length of an Ed25519 public key in bytes.
	 */
	private const PUBLIC_KEY_BYTES = 32;

	/**
	 * Length of an Ed25519 signature in bytes. Sodium throws on a wrong length instead of returning
	 * false, so garbage must be rejected before the call (ADR-096).
	 */
	private const SIGNATURE_BYTES = 64;

	/**
	 * Whether `$signature` is a genuine signature by `$publicKey` over `$payload`.
	 *
	 * @param string $payload Bytes as published, never re-encoded.
	 * @param string $signature Base64url detached signature.
	 * @param string $publicKey Base64url Ed25519 public key.
	 * @return bool
	 */
	public static function matches( string $payload, string $signature, string $publicKey ): bool {
		if ( '' === $payload || ! \function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			return false;
		}

		$decodedSignature = self::decode( $signature );
		$decodedPublic    = self::decode( $publicKey );

		if ( null === $decodedSignature || null === $decodedPublic ) {
			return false;
		}

		if ( self::SIGNATURE_BYTES !== \strlen( $decodedSignature ) || self::PUBLIC_KEY_BYTES !== \strlen( $decodedPublic ) ) {
			return false;
		}

		return \sodium_crypto_sign_verify_detached( $decodedSignature, $payload, $decodedPublic );
	}

	/**
	 * Strict base64url decode.
	 *
	 * @param string $value Encoded value.
	 * @return string|null
	 */
	private static function decode( string $value ): ?string {
		if ( '' === \trim( $value ) ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- base64url is the signature format, not obfuscation.
		$decoded = \base64_decode( \strtr( \trim( $value ), '-_', '+/' ), true );

		return false === $decoded ? null : $decoded;
	}
}
