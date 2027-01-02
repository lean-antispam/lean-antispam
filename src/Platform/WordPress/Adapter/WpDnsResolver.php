<?php
/**
 * Mail-domain lookup through the host's own resolver, cached in a transient (P7.4, ADR-103).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\DnsResolverInterface;
use AntiSpam\Core\Domain\DnsAnswer;
use AntiSpam\Core\Domain\DnsLookupStatus;

/**
 * The only network call the free plugin makes, and it is not a call home: the question goes to the
 * resolver this server already uses for its own mail, and only the *domain* is asked about — never the
 * address, never the site, never a vendor.
 *
 * Three deliberate limits:
 *
 * - one lookup per domain per day (transient keyed by a hash, so a shared object cache holds no
 *   domains), because a domain either accepts mail or does not; spam waves use many addresses on
 *   few domains;
 * - a 300 ms budget: PHP cannot cancel a blocking resolver call, so the budget is measured — an answer
 *   that arrives too late is treated as "unknown" (no signal) and remembered for five minutes, so a
 *   broken resolver costs one slow request instead of one per comment;
 * - no `@` and no exception: a failure is `unknown`, which the detector reads as silence.
 */
final class WpDnsResolver implements DnsResolverInterface {

	/**
	 * Measured budget for one lookup, in milliseconds.
	 */
	public const TIMEOUT_MS = 300;

	/**
	 * How long a definite answer is trusted, in seconds.
	 */
	private const CACHE_TTL = 86400;

	/**
	 * How long "we could not find out" is remembered, in seconds.
	 */
	private const DEGRADED_TTL = 300;

	/**
	 * Transient key prefix.
	 */
	private const KEY_PREFIX = 'antispam_dns_';

	/**
	 * Whether the domain can receive mail.
	 *
	 * @param string $domain Domain part of an email address.
	 * @return DnsAnswer
	 */
	public function mx( string $domain ): DnsAnswer {
		$domain = \strtolower( \trim( $domain ) );

		if ( ! $this->isResolvable( $domain ) ) {
			return DnsAnswer::unknown();
		}

		$key    = self::KEY_PREFIX . \substr( \hash( 'sha256', $domain ), 0, 24 );
		$cached = \function_exists( 'get_transient' ) ? \get_transient( $key ) : false;

		if ( \is_string( $cached ) ) {
			$status = DnsLookupStatus::tryFrom( $cached );

			if ( null !== $status ) {
				return DnsAnswer::fromStatus( $status );
			}
		}

		$answer = $this->lookup( $domain );

		if ( \function_exists( 'set_transient' ) ) {
			\set_transient(
				$key,
				$answer->status()->value,
				DnsLookupStatus::Unknown === $answer->status() ? self::DEGRADED_TTL : self::CACHE_TTL
			);
		}

		return $answer;
	}

	/**
	 * One real lookup, with the RFC 5321 fallback to the domain's own address record.
	 *
	 * @param string $domain Validated domain.
	 * @return DnsAnswer
	 */
	private function lookup( string $domain ): DnsAnswer {
		if ( ! \function_exists( 'dns_get_record' ) ) {
			return DnsAnswer::unknown();
		}

		$started = \microtime( true );
		$records = \dns_get_record( $domain, \DNS_MX );
		$elapsed = ( \microtime( true ) - $started ) * 1000;

		if ( $elapsed > self::TIMEOUT_MS ) {
			return DnsAnswer::unknown();
		}

		if ( ! \is_array( $records ) ) {
			return DnsAnswer::unknown();
		}

		if ( array() !== $records ) {
			return DnsAnswer::deliverable();
		}

		// No MX is not "no mail": RFC 5321 §5.1 makes the host itself the implicit MX.
		if ( \checkdnsrr( $domain, 'A' ) || \checkdnsrr( $domain, 'AAAA' ) ) {
			return DnsAnswer::deliverable();
		}

		return DnsAnswer::missing();
	}

	/**
	 * Whether the name is worth asking a resolver about.
	 *
	 * @param string $domain Candidate.
	 * @return bool
	 */
	private function isResolvable( string $domain ): bool {
		if ( \strlen( $domain ) > 253 || ! \str_contains( $domain, '.' ) ) {
			return false;
		}

		return 1 === \preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $domain );
	}
}
