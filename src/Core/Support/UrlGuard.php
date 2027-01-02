<?php
/**
 * SSRF guard for every outbound request the plugin makes (docs/TESTING.md T8.6).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;

/**
 * Pure: no DNS resolution here. The adapter resolves the host and passes every address back
 * through `allowsAddress()`, so a hostile DNS answer cannot smuggle a request to localhost.
 */
final class UrlGuard {

	/**
	 * Schemes we are willing to talk to.
	 *
	 * @var list<string>
	 */
	private const ALLOWED_SCHEMES = array( 'https', 'http' );

	/**
	 * Hosts that must never be contacted, regardless of resolution.
	 *
	 * @var list<string>
	 */
	private const BLOCKED_HOSTS = array( 'localhost', 'localhost.localdomain', 'metadata.google.internal', 'instance-data' );

	/**
	 * Validates the URL itself.
	 *
	 * @param string $url Candidate URL.
	 * @return Result< string> Successful value is the normalised URL.
	 */
	public function check( string $url ): Result {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- validation only; the URL is never used as a filesystem path.
		$parts = \parse_url( $url );

		if ( ! \is_array( $parts ) || ! isset( $parts['scheme'] ) ) {
			return Result::err( new Failure( 'http.invalid_url' ) );
		}

		$scheme = \strtolower( $parts['scheme'] );
		$host   = \strtolower( \trim( $parts['host'] ?? '', '[]' ) );

		if ( ! \in_array( $scheme, self::ALLOWED_SCHEMES, true ) ) {
			return Result::err( new Failure( 'http.scheme_not_allowed', $scheme ) );
		}

		if ( '' === $host ) {
			return Result::err( new Failure( 'http.invalid_url' ) );
		}

		if ( \in_array( $host, self::BLOCKED_HOSTS, true ) ) {
			return Result::err( new Failure( 'http.host_blocked', $host ) );
		}

		if ( \str_ends_with( $host, '.localhost' ) || \str_ends_with( $host, '.internal' ) ) {
			return Result::err( new Failure( 'http.host_blocked', $host ) );
		}

		if ( IpAddress::isValid( $host ) ) {
			$address = IpAddress::fromString( $host );

			if ( ! $this->allowsAddress( $address ) ) {
				return Result::err( new Failure( 'http.private_address', (string) $address ) );
			}
		}

		if ( isset( $parts['port'] ) && \in_array( $parts['port'], array( 22, 23, 25, 3306, 5432, 6379, 11211 ), true ) ) {
			return Result::err( new Failure( 'http.port_blocked', (string) $parts['port'] ) );
		}

		return Result::ok( $url );
	}

	/**
	 * Whether a resolved address may be contacted.
	 *
	 * @param IpAddress $address Resolved address.
	 * @return bool
	 */
	public function allowsAddress( IpAddress $address ): bool {
		if ( $address->isLoopback() || $address->isPrivate() ) {
			return false;
		}

		// Link-local (169.254.0.0/16, fe80::/10) covers cloud metadata endpoints.
		$value = (string) $address;

		if ( \str_starts_with( $value, '169.254.' ) || \str_starts_with( $value, 'fe80:' ) ) {
			return false;
		}

		// IPv6 unique-local (fc00::/7).
		if ( 6 === $address->version() && 1 === \preg_match( '/^f[cd][0-9a-f]{2}:/', $value ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Validates every address a host resolved to.
	 *
	 * @param list<string> $addresses Resolved addresses as strings.
	 * @return Result< string> Successful value is the first address.
	 */
	public function checkResolved( array $addresses ): Result {
		if ( array() === $addresses ) {
			return Result::err( new Failure( 'http.no_address' ) );
		}

		foreach ( $addresses as $candidate ) {
			if ( ! IpAddress::isValid( $candidate ) ) {
				return Result::err( new Failure( 'http.bad_address', $candidate ) );
			}

			if ( ! $this->allowsAddress( IpAddress::fromString( $candidate ) ) ) {
				return Result::err( new Failure( 'http.private_address', $candidate ) );
			}
		}

		return Result::ok( $addresses[0] );
	}
}
