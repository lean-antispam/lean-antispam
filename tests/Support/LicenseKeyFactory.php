<?php
/**
 * Mints vendor-signed licence keys for tests (Ed25519, real signatures).
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use RuntimeException;

/**
 * Tests must not hand-roll the key format: if the factory and the verifier disagree, the verifier is
 * wrong, and only a real signature proves otherwise. Keys are signed with a per-run keypair, so a
 * key from one factory is rejected by a verifier trusting another — that is the forgery test.
 */
final class LicenseKeyFactory {

	/**
	 * Builds the factory from a generated keypair.
	 *
	 * @param non-empty-string $secretKey Ed25519 secret key.
	 * @param non-empty-string $publicKey Ed25519 public key.
	 */
	private function __construct(
		private readonly string $secretKey,
		private readonly string $publicKey
	) {
	}

	/**
	 * Generates a fresh keypair.
	 *
	 * @return self
	 *
	 * @throws RuntimeException When sodium is unavailable.
	 */
	public static function create(): self {
		if ( ! \function_exists( 'sodium_crypto_sign_keypair' ) ) {
			throw new RuntimeException( 'The licence contract needs ext-sodium (Ed25519) to sign test keys.' );
		}

		$keypair = \sodium_crypto_sign_keypair();

		// The sodium stubs already type both halves as non-empty strings.
		return new self( \sodium_crypto_sign_secretkey( $keypair ), \sodium_crypto_sign_publickey( $keypair ) );
	}

	/**
	 * Public key the verifier under test must trust, base64url encoded.
	 *
	 * @return string
	 */
	public function publicKey(): string {
		return self::encode( $this->publicKey );
	}

	/**
	 * Key with the given claims, signed by this factory.
	 *
	 * @param array<string,mixed> $claims Payload claims; `expires` defaults to +30 days.
	 * @return string
	 *
	 * @throws RuntimeException When the claims cannot be encoded.
	 */
	public function key( array $claims = array() ): string {
		$payload = \json_encode(
			\array_merge(
				array(
					'id'      => 'lic_test',
					'sites'   => 1,
					'plan'    => 'solo',
					'expires' => \gmdate( 'c', \time() + ( 30 * \DAY_IN_SECONDS ) ),
				),
				$claims
			)
		);

		if ( ! \is_string( $payload ) ) {
			throw new RuntimeException( 'Cannot encode licence claims.' );
		}

		$encoded = self::encode( $payload );

		return 'LA1.' . $encoded . '.' . self::encode( \sodium_crypto_sign_detached( $encoded, $this->secretKey ) );
	}

	/**
	 * Base64url without padding, matching the plugin's decoder.
	 *
	 * @param string $raw Bytes.
	 * @return string
	 */
	private static function encode( string $raw ): string {
		return \rtrim( \strtr( \base64_encode( $raw ), '+/', '-_' ), '=' );
	}
}
