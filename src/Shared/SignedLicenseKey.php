<?php
/**
 * Verification of a vendor-signed licence key: Ed25519, no network, no state.
 *
 * @package AntiSpam\Shared
 */

declare( strict_types = 1 );

namespace AntiSpam\Shared;

use AntiSpam\Core\Domain\Entitlement;
use AntiSpam\Core\Domain\LicenseStatus;
use AntiSpam\Core\Domain\Plan;
use AntiSpam\Core\Domain\RevocationList;
use DateTimeImmutable;
use Psr\Clock\ClockInterface;

/**
 * Key format: `LA1.<base64url payload>.<base64url signature>`, where the signature is Ed25519 over
 * the **encoded payload text**. The plugin ships only the public key, so a key cannot be minted
 * locally and nothing calls home (ADR-062). A key that does not verify is `Invalid`, never
 * `Active`: forgeries must fail closed, while an expired key fails *open* into Free.
 */
final class SignedLicenseKey {

	/**
	 * Prefix so a future format (v2, different curve) can be told apart from this one.
	 */
	public const PREFIX = 'LA1';

	/**
	 * Length of an Ed25519 public key in bytes.
	 */
	private const PUBLIC_KEY_BYTES = 32;

	/**
	 * Length of an Ed25519 signature in bytes. Sodium throws on a wrong length instead of returning
	 * false, so a pasted run of garbage must be rejected before the call (ADR-096).
	 */
	private const SIGNATURE_BYTES = 64;

	/**
	 * Builds the verifier.
	 *
	 * @param ClockInterface      $clock Injected clock, used for the expiry check.
	 * @param string              $publicKey Vendor public key, base64url encoded.
	 * @param RevocationList|null $revoked Refunded ids from the bundled list, when one is trustworthy.
	 */
	public function __construct(
		private readonly ClockInterface $clock,
		private readonly string $publicKey,
		private readonly ?RevocationList $revoked = null
	) {
	}

	/**
	 * Entitlement carried by a key, or the failure state it deserves.
	 *
	 * @param string|null $key Licence key as the site owner pasted it.
	 * @return Entitlement
	 */
	public function entitlementFor( ?string $key ): Entitlement {
		$presented = \is_string( $key ) ? \trim( $key ) : '';

		if ( '' === $presented ) {
			return Entitlement::free();
		}

		$payload = $this->verifiedPayload( $presented );

		if ( null === $payload ) {
			return Entitlement::of( Plan::Free, LicenseStatus::Invalid );
		}

		$plan = \is_string( $payload['plan'] ?? null ) ? Plan::tryFrom( $payload['plan'] ) : null;

		if ( null === $plan ) {
			return Entitlement::of( Plan::Free, LicenseStatus::Invalid );
		}

		$sites = \is_int( $payload['sites'] ?? null ) && $payload['sites'] > 0 ? $payload['sites'] : null;

		// A refund wins over everything else: the key is genuine, it simply must not unlock anything.
		$id = \is_string( $payload['id'] ?? null ) ? $payload['id'] : '';

		if ( null !== $this->revoked && $this->revoked->isRevoked( $id ) ) {
			return Entitlement::of( $plan, LicenseStatus::Revoked, $sites );
		}

		$expiry = $this->expiry( $payload['expires'] ?? null );

		if ( null === $expiry ) {
			return Entitlement::of( Plan::Free, LicenseStatus::Invalid );
		}

		return $expiry > $this->clock->now()
			? Entitlement::of( $plan, LicenseStatus::Active, $sites, $expiry )
			: Entitlement::of( $plan, LicenseStatus::Expired, $sites, $expiry );
	}

	/**
	 * Payload of a correctly signed key, or null.
	 *
	 * @param string $key Presented key.
	 * @return array<string,mixed>|null
	 */
	private function verifiedPayload( string $key ): ?array {
		if ( ! \function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
			// No Ed25519 available (extension disabled and no sodium_compat): nothing can be trusted.
			return null;
		}

		$parts = \explode( '.', $key );

		if ( 3 !== \count( $parts ) || self::PREFIX !== $parts[0] ) {
			return null;
		}

		$payload   = self::decode( $parts[1] );
		$signature = self::decode( $parts[2] );
		$public    = self::decode( $this->publicKey );

		if ( null === $payload || null === $signature || null === $public ) {
			return null;
		}

		if ( self::SIGNATURE_BYTES !== \strlen( $signature ) || self::PUBLIC_KEY_BYTES !== \strlen( $public ) ) {
			return null;
		}

		if ( ! \sodium_crypto_sign_verify_detached( $signature, $parts[1], $public ) ) {
			return null;
		}

		$decoded = \json_decode( $payload, true );

		return \is_array( $decoded ) ? $decoded : null;
	}

	/**
	 * Parses the expiry claim.
	 *
	 * @param mixed $claim Value from the payload.
	 * @return DateTimeImmutable|null
	 */
	private function expiry( mixed $claim ): ?DateTimeImmutable {
		if ( ! \is_string( $claim ) ) {
			return null;
		}

		$parsed = DateTimeImmutable::createFromFormat( \DateTimeInterface::ATOM, $claim );

		return $parsed instanceof DateTimeImmutable ? $parsed : null;
	}

	/**
	 * Base64url decode, strict: a key either decodes or is not a key.
	 *
	 * @param string $value Encoded value.
	 * @return string|null
	 */
	private static function decode( string $value ): ?string {
		if ( '' === $value ) {
			return null;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- base64url is the licence key format, not obfuscation.
		$decoded = \base64_decode( \strtr( $value, '-_', '+/' ), true );

		return false === $decoded ? null : $decoded;
	}
}
