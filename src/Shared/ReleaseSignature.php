<?php
/**
 * Detached Ed25519 signature over a release artifact (ADR-081).
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

/**
 * The same primitive the project already uses for licence keys, pointed at a different question: not
 * "did the vendor sell this site a plan" but "did the vendor build this file".
 *
 * What it buys: a visitor who downloads a build from anywhere can check it against the vendor's public
 * key before installing, so a tampered or re-packed archive is detectable. What it does not buy: it
 * cannot stop a fork — GPL allows forks, and the signature only ever claims "this is the vendor's
 * build", which is exactly the claim a fork cannot make (that is what the trademark file is for).
 *
 * Signing and verifying live in one class so the gate that checks a release and the tool that makes one
 * can never disagree about the format.
 */
final class ReleaseSignature {

	/**
	 * Signature length in bytes.
	 */
	public const SIGNATURE_BYTES = 64;

	/**
	 * Public key length in bytes.
	 */
	public const PUBLIC_KEY_BYTES = 32;

	/**
	 * File holding the checksums of one release.
	 */
	public const CHECKSUMS = 'SHA256SUMS';

	/**
	 * Suffix appended to an artifact name.
	 */
	public const SUFFIX = '.sig';

	/**
	 * Whether the platform can sign and verify at all.
	 *
	 * @return bool
	 */
	public static function isAvailable(): bool {
		return \function_exists( 'sodium_crypto_sign_detached' ) && \function_exists( 'sodium_crypto_sign_verify_detached' );
	}

	/**
	 * Signs the bytes of a file.
	 *
	 * @param string $path File to sign.
	 * @param string $secretKey base64url Ed25519 secret key.
	 * @return string|null base64url signature, null when signing is impossible.
	 */
	public static function signFile( string $path, string $secretKey ): ?string {
		if ( ! self::isAvailable() || ! \is_readable( $path ) ) {
			return null;
		}

		$secret = self::decode( $secretKey );
		$bytes  = \file_get_contents( $path );

		$expected = \defined( 'SODIUM_CRYPTO_SIGN_SECRETKEYBYTES' ) ? \constant( 'SODIUM_CRYPTO_SIGN_SECRETKEYBYTES' ) : 64;

		if ( null === $secret || \strlen( $secret ) !== $expected || ! \is_string( $bytes ) ) {
			return null;
		}

		return self::encode( \sodium_crypto_sign_detached( $bytes, $secret ) );
	}

	/**
	 * Verifies a base64url signature over a file.
	 *
	 * @param string $path File that was signed.
	 * @param string $signature base64url signature.
	 * @param string $publicKey base64url Ed25519 public key.
	 * @return bool
	 */
	public static function verifyFile( string $path, string $signature, string $publicKey ): bool {
		if ( ! self::isAvailable() || ! \is_readable( $path ) ) {
			return false;
		}

		$key   = self::decode( $publicKey );
		$bytes = self::decode( \trim( $signature ) );
		$body  = \file_get_contents( $path );

		if ( null === $key || self::PUBLIC_KEY_BYTES !== \strlen( $key ) ) {
			return false;
		}

		if ( null === $bytes || self::SIGNATURE_BYTES !== \strlen( $bytes ) || ! \is_string( $body ) ) {
			return false;
		}

		return \sodium_crypto_sign_verify_detached( $bytes, $body, $key );
	}

	/**
	 * `SHA256SUMS` body for the given files: `<sha256>  <name>` per line, sorted by name.
	 *
	 * @param array<string,string> $paths File name => absolute path.
	 * @return string
	 */
	public static function checksums( array $paths ): string {
		\ksort( $paths );

		$lines = array();

		foreach ( $paths as $name => $path ) {
			$hash = \is_readable( $path ) ? \hash_file( 'sha256', $path ) : false;

			if ( \is_string( $hash ) ) {
				$lines[] = $hash . '  ' . $name;
			}
		}

		return array() === $lines ? '' : \implode( "\n", $lines ) . "\n";
	}

	/**
	 * A fresh keypair, encoded for the environment.
	 *
	 * @return array{secret:string,public:string}|null Null when sodium is unavailable.
	 */
	public static function keygen(): ?array {
		if ( ! \function_exists( 'sodium_crypto_sign_keypair' ) ) {
			return null;
		}

		$keypair = \sodium_crypto_sign_keypair();

		return array(
			'secret' => self::encode( \sodium_crypto_sign_secretkey( $keypair ) ),
			'public' => self::encode( \sodium_crypto_sign_publickey( $keypair ) ),
		);
	}

	/**
	 * Encodes bytes as base64url without padding.
	 *
	 * @param string $value Raw bytes.
	 * @return string
	 */
	private static function encode( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- key material is binary; base64url is the documented format.
		return \rtrim( \strtr( \base64_encode( $value ), '+/', '-_' ), '=' );
	}

	/**
	 * Decodes a base64url value, strictly.
	 *
	 * @param string $value Encoded value.
	 * @return string|null
	 */
	private static function decode( string $value ): ?string {
		if ( '' === $value ) {
			return null;
		}

		$padded  = \strtr( $value, '-_', '+/' );
		$padded .= \str_repeat( '=', ( 4 - \strlen( $padded ) % 4 ) % 4 );

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- decoding a key or a signature, nothing is executed.
		$raw = \base64_decode( $padded, true );

		return \is_string( $raw ) ? $raw : null;
	}
}
