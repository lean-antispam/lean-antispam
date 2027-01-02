<?php
/**
 * Validated, canonical IP address (IPv4 or IPv6).
 *
 * @package AntiSpam\Core\Domain
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Domain;

use InvalidArgumentException;

/**
 * Zeroes the host part so the value can be stored and exported (docs/TESTING.md T14).
 */
final class IpAddress {

	/**
	 * IPv4 blocks that are not a public unicast address: RFC1918, "this network", loopback,
	 * link-local and the reserved 240.0.0.0/4 (which contains the broadcast address).
	 *
	 * @var list<string>
	 */
	private const NON_PUBLIC_V4 = array(
		'0.0.0.0/8',
		'10.0.0.0/8',
		'127.0.0.0/8',
		'169.254.0.0/16',
		'172.16.0.0/12',
		'192.168.0.0/16',
		'240.0.0.0/4',
	);

	/**
	 * IPv6 equivalents: unspecified, loopback, documentation prefix, ULA and link-local.
	 *
	 * @var list<string>
	 */
	private const NON_PUBLIC_V6 = array(
		'::/128',
		'::1/128',
		'2001:db8::/32',
		'fc00::/7',
		'fe80::/10',
	);

	/**
	 * Canonical textual form (inet_ntop output).
	 *
	 * @var string
	 */
	private readonly string $value;

	/**
	 * 4 or 6.
	 *
	 * @var int
	 */
	private readonly int $version;

	/**
	 * Use fromString().
	 *
	 * @param string $value Canonical form.
	 * @param int    $version 4 or 6.
	 */
	private function __construct( string $value, int $version ) {
		$this->value   = $value;
		$this->version = $version;
	}

	/**
	 * Parses and canonicalises an address.
	 *
	 * @param string $raw May carry a zone id ("%eth0") or surrounding whitespace.
	 * @return self
	 *
	 * @throws InvalidArgumentException When the argument is invalid.
	 */
	public static function fromString( string $raw ): self {
		$candidate = \trim( $raw );
		$zone      = \strpos( $candidate, '%' );

		if ( false !== $zone ) {
			$candidate = \substr( $candidate, 0, $zone );
		}

		if ( false === \filter_var( $candidate, \FILTER_VALIDATE_IP ) ) {
			throw new InvalidArgumentException( 'Not a valid IP address.' );
		}

		$packed    = \inet_pton( $candidate );
		$canonical = false === $packed ? false : \inet_ntop( $packed );

		if ( false === $canonical ) {
			throw new InvalidArgumentException( 'IP address cannot be canonicalised.' );
		}

		return new self( $canonical, \str_contains( $canonical, ':' ) ? 6 : 4 );
	}

	/**
	 * Validity check without exceptions.
	 *
	 * @param string $raw Candidate.
	 * @return bool
	 */
	public static function isValid( string $raw ): bool {
		$candidate = \trim( $raw );
		$zone      = \strpos( $candidate, '%' );

		if ( false !== $zone ) {
			$candidate = \substr( $candidate, 0, $zone );
		}

		return false !== \filter_var( $candidate, \FILTER_VALIDATE_IP );
	}

	/**
	 * IP version.
	 *
	 * @return int
	 */
	public function version(): int {
		return $this->version;
	}

	/**
	 * Address with the host part removed: /24 for IPv4, /48 for IPv6.
	 *
	 * @return self
	 */
	public function anonymized(): self {
		if ( 4 === $this->version ) {
			$octets = \explode( '.', $this->value );

			return new self( $octets[0] . '.' . $octets[1] . '.' . $octets[2] . '.0', 4 );
		}

		$packed = \inet_pton( $this->value );

		if ( false === $packed ) {
			return $this;
		}

		$masked = \substr( $packed, 0, 6 ) . \str_repeat( "\0", 10 );
		$text   = \inet_ntop( $masked );

		return false === $text ? $this : new self( $text, 6 );
	}

	/**
	 * Non-reversible identity for storage and federation.
	 *
	 * @param string $salt Per-site secret.
	 * @return string
	 */
	public function hash( string $salt ): string {
		return \hash_hmac( 'sha256', $this->value, $salt );
	}

	/**
	 * The address a rate-limit bucket belongs to.
	 *
	 * IPv4 is one subscriber per address, so the address itself. IPv6 gives every subscriber a /64 —
	 * keying on the full address would hand an attacker 2^64 fresh buckets and no limit at all
	 * (ADR-107).
	 *
	 * @return self
	 */
	public function networkKey(): self {
		if ( 4 === $this->version ) {
			return $this;
		}

		$packed = \inet_pton( $this->value );

		if ( false === $packed ) {
			return $this;
		}

		$masked = \substr( $packed, 0, 8 ) . \str_repeat( "\0", 8 );
		$text   = \inet_ntop( $masked );

		return false === $text ? $this : new self( $text, 6 );
	}

	/**
	 * Whether the string is a CIDR block of a family we understand.
	 *
	 * @param string $cidr Candidate, e.g. `203.0.113.0/24` or `2001:db8::/32`.
	 * @return bool
	 */
	public static function isCidr( string $cidr ): bool {
		$parts = \explode( '/', \trim( $cidr ) );

		if ( 2 !== \count( $parts ) || ! \ctype_digit( $parts[1] ) ) {
			return false;
		}

		$base = self::isValid( $parts[0] ) ? self::fromString( $parts[0] ) : null;

		if ( null === $base ) {
			return false;
		}

		$bits = (int) $parts[1];

		return $bits >= 0 && $bits <= ( 4 === $base->version() ? 32 : 128 );
	}

	/**
	 * Whether this address falls inside a CIDR block.
	 *
	 * Pure and stdlib-only (ADR-108): the owner's own rules are matched here, so no GeoIP database and
	 * no dependency enters the package. A malformed block or a mismatched family answers `false` —
	 * a rule that cannot be understood must never block somebody.
	 *
	 * @param string $cidr Block, e.g. `203.0.113.0/24`.
	 * @return bool
	 */
	public function inRange( string $cidr ): bool {
		if ( ! self::isCidr( $cidr ) ) {
			return false;
		}

		[ $base, $bits ] = \explode( '/', \trim( $cidr ) );
		$packed          = \inet_pton( $this->value );
		$network         = \inet_pton( \trim( $base ) );

		if ( false === $packed || false === $network || \strlen( $packed ) !== \strlen( $network ) ) {
			return false;
		}

		$full = \intdiv( (int) $bits, 8 );
		$rest = (int) $bits % 8;

		if ( \substr( $packed, 0, $full ) !== \substr( $network, 0, $full ) ) {
			return false;
		}

		if ( 0 === $rest ) {
			return true;
		}

		return ( \ord( $packed[ $full ] ) >> ( 8 - $rest ) ) === ( \ord( $network[ $full ] ) >> ( 8 - $rest ) );
	}

	/**
	 * Private or reserved range (RFC1918, loopback, link-local, IPv6 ULA and documentation prefix).
	 *
	 * The table is inlined on purpose. `filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE
	 * | FILTER_FLAG_NO_RES_RANGE )` was the original implementation, but PHP's list of "reserved"
	 * blocks drifts between releases: 2001:db8::/32 counted as reserved up to 8.3.6 and stopped
	 * counting in later builds. A spam/SSRF decision must not depend on the host's patch level.
	 *
	 * @return bool
	 */
	public function isPrivate(): bool {
		$packed = \inet_pton( $this->value );

		if ( false === $packed ) {
			return true;
		}

		$ranges = 4 === $this->version ? self::NON_PUBLIC_V4 : self::NON_PUBLIC_V6;

		foreach ( $ranges as $cidr ) {
			$parts = \explode( '/', $cidr );
			$base  = \inet_pton( $parts[0] );

			if ( false === $base ) {
				continue;
			}

			if ( self::samePrefix( $packed, $base, (int) ( $parts[1] ?? 0 ) ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Compares the first $bits bits of two packed addresses.
	 *
	 * @param string $packed Packed candidate address.
	 * @param string $base Packed network address.
	 * @param int    $bits Prefix length.
	 * @return bool
	 */
	private static function samePrefix( string $packed, string $base, int $bits ): bool {
		$whole = \intdiv( $bits, 8 );
		$rest  = $bits % 8;

		if ( \substr( $packed, 0, $whole ) !== \substr( $base, 0, $whole ) ) {
			return false;
		}

		if ( 0 === $rest ) {
			return true;
		}

		$mask = ( 0xFF << ( 8 - $rest ) ) & 0xFF;

		return ( \ord( $packed[ $whole ] ) & $mask ) === ( \ord( $base[ $whole ] ) & $mask );
	}

	/**
	 * Loopback address.
	 *
	 * @return bool
	 */
	public function isLoopback(): bool {
		return '127.0.0.1' === $this->value || '::1' === $this->value;
	}

	/**
	 * Equality.
	 *
	 * @param self $other Other address.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return $this->value === $other->value;
	}

	/**
	 * Canonical form.
	 *
	 * @return string
	 */
	public function __toString(): string {
		return $this->value;
	}
}
