<?php
/**
 * Which names are worth asking a resolver about (RFC 2606/6761).
 *
 * @package AntiSpam\Core\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Support;

/**
 * One place, because two callers ask it: the per-submission detector and the history-wide audit. Test
 * suites and local development live in these zones, and a lookup there is both pointless and slow — a
 * `dns_get_record` on `.test` waits for a timeout that never needed to happen.
 */
final class PublicDomain {

	/**
	 * Suffixes reserved for documentation, testing and local names.
	 *
	 * @var list<string>
	 */
	private const NON_PUBLIC_SUFFIXES = array( '.example', '.invalid', '.local', '.localhost', '.test' );

	/**
	 * Whether the domain can be in the public DNS.
	 *
	 * @param string $domain Domain part of an email address.
	 * @return bool
	 */
	public static function isPublic( string $domain ): bool {
		$domain = \strtolower( \trim( $domain ) );

		if ( ! \str_contains( $domain, '.' ) ) {
			return false;
		}

		foreach ( self::NON_PUBLIC_SUFFIXES as $suffix ) {
			if ( \str_ends_with( $domain, $suffix ) ) {
				return false;
			}
		}

		return true;
	}
}
