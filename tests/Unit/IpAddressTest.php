<?php
/**
 * Unit tests for IpAddress (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\IpAddress;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Canonicalisation, anonymisation, hashing and range classification.
 */
final class IpAddressTest extends TestCase {

	/**
	 * IPv4 is stored canonically.
	 *
	 * @return void
	 */
	public function test_parses_ipv4(): void {
		$ip = IpAddress::fromString( ' 203.0.113.7 ' );

		self::assertSame( '203.0.113.7', (string) $ip );
		self::assertSame( 4, $ip->version() );
	}

	/**
	 * IPv6 is compressed by inet_ntop, so equal addresses compare equal.
	 *
	 * @return void
	 */
	public function test_canonicalises_ipv6(): void {
		$expanded = IpAddress::fromString( '2001:0db8:0000:0000:0000:0000:0000:0001' );
		$short    = IpAddress::fromString( '2001:db8::1' );

		self::assertSame( '2001:db8::1', (string) $expanded );
		self::assertTrue( $expanded->equals( $short ) );
		self::assertSame( 6, $expanded->version() );
	}

	/**
	 * Zone identifiers are stripped (T8.10).
	 *
	 * @return void
	 */
	public function test_strips_zone_identifier(): void {
		self::assertSame( 'fe80::1', (string) IpAddress::fromString( 'fe80::1%eth0' ) );
	}

	/**
	 * Garbage is rejected.
	 *
	 * @return void
	 */
	public function test_rejects_invalid_address(): void {
		self::assertFalse( IpAddress::isValid( 'not-an-ip' ) );
		self::assertFalse( IpAddress::isValid( '999.1.1.1' ) );
		self::assertFalse( IpAddress::isValid( '' ) );

		$threw = false;

		try {
			IpAddress::fromString( '1.2.3' );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * IPv4 anonymisation keeps the /24.
	 *
	 * @return void
	 */
	public function test_anonymizes_ipv4_to_slash_24(): void {
		self::assertSame( '203.0.113.0', (string) IpAddress::fromString( '203.0.113.77' )->anonymized() );
	}

	/**
	 * IPv6 anonymisation keeps the /48.
	 *
	 * @return void
	 */
	public function test_anonymizes_ipv6_to_slash_48(): void {
		self::assertSame( '2001:db8:1::', (string) IpAddress::fromString( '2001:db8:1:2:3:4:5:6' )->anonymized() );
	}

	/**
	 * Hashes are deterministic and salt-dependent (T14).
	 *
	 * @return void
	 */
	public function test_hash_is_salt_dependent(): void {
		$ip = IpAddress::fromString( '203.0.113.7' );

		self::assertSame( $ip->hash( 'salt-a' ), $ip->hash( 'salt-a' ) );
		self::assertTrue( $ip->hash( 'salt-a' ) !== $ip->hash( 'salt-b' ) );
		self::assertSame( 64, \strlen( $ip->hash( 'salt-a' ) ) );
	}

	/**
	 * Private, reserved and loopback ranges are recognised.
	 *
	 * @return void
	 */
	public function test_classifies_ranges(): void {
		self::assertTrue( IpAddress::fromString( '10.1.2.3' )->isPrivate() );
		self::assertTrue( IpAddress::fromString( '192.168.0.5' )->isPrivate() );
		self::assertFalse( IpAddress::fromString( '8.8.8.8' )->isPrivate() );
		self::assertTrue( IpAddress::fromString( '127.0.0.1' )->isLoopback() );
		self::assertTrue( IpAddress::fromString( '::1' )->isLoopback() );
		self::assertFalse( IpAddress::fromString( '127.0.0.2' )->isLoopback() );
	}

	/**
	 * Surrounding whitespace is accepted by both the strict and the boolean parser.
	 *
	 * @return void
	 */
	public function test_whitespace_is_trimmed_everywhere(): void {
		self::assertTrue( IpAddress::isValid( "\t203.0.113.7\n" ) );
		self::assertSame( '203.0.113.7', (string) IpAddress::fromString( " 203.0.113.7\t" ) );
		self::assertSame( '2001:db8::1', (string) IpAddress::fromString( ' 2001:db8::1 ' ) );
		self::assertFalse( IpAddress::isValid( '  ' ) );
	}

	/**
	 * Anonymised and network-key addresses keep their family version, so the second pass compares
	 * them against the same kind of CIDR.
	 *
	 * @return void
	 */
	public function test_derived_addresses_keep_their_version(): void {
		$v4 = IpAddress::fromString( '203.0.113.77' );
		$v6 = IpAddress::fromString( '2001:db8:abcd:1234:5678::9' );

		self::assertSame( 4, $v4->version() );
		self::assertSame( '203.0.113.0', (string) $v4->anonymized() );
		self::assertSame( 4, $v4->anonymized()->version() );
		self::assertSame( $v4, $v4->networkKey() );

		self::assertSame( '2001:db8:abcd::', (string) $v6->anonymized() );
		self::assertSame( 6, $v6->anonymized()->version() );
		self::assertSame( '2001:db8:abcd:1234::', (string) $v6->networkKey() );
		self::assertSame( 6, $v6->networkKey()->version() );

		// Two addresses in the same /64 share a rate-limit bucket; a neighbour /64 does not.
		self::assertTrue(
			IpAddress::fromString( '2001:db8:abcd:1234::1' )->networkKey()->equals(
				IpAddress::fromString( '2001:db8:abcd:1234:ffff:ffff:ffff:ffff' )->networkKey()
			)
		);
		self::assertFalse(
			IpAddress::fromString( '2001:db8:abcd:1234::1' )->networkKey()->equals(
				IpAddress::fromString( '2001:db8:abcd:1235::1' )->networkKey()
			)
		);
	}

	/**
	 * Equality is canonical, not textual.
	 *
	 * @return void
	 */
	public function test_equality_is_canonical(): void {
		self::assertTrue( IpAddress::fromString( '2001:0db8::1' )->equals( IpAddress::fromString( '2001:db8::1' ) ) );
		self::assertFalse( IpAddress::fromString( '203.0.113.7' )->equals( IpAddress::fromString( '203.0.113.8' ) ) );
		self::assertFalse( IpAddress::fromString( '203.0.113.7' )->equals( IpAddress::fromString( '2001:db8::1' ) ) );
	}

	/**
	 * Both edges of every non-public block: the last address inside a prefix is classified as
	 * non-public, its direct neighbour is not. A prefix comparison that only looks at whole octets
	 * (/8, /16, /24) satisfies the test above and fails here; so does a mask of the wrong width for
	 * /4, /7, /10 and /12.
	 *
	 * @return void
	 */
	public function test_non_public_range_edges(): void {
		$inside = array(
			'0.255.255.255',
			'10.255.255.255',
			'127.255.255.255',
			'169.254.255.255',
			'172.31.255.255',
			'192.168.255.255',
			'240.0.0.0',
			'255.255.255.255',
			'::',
			'2001:db8:ffff:ffff:ffff:ffff:ffff:ffff',
			'fc00::',
			'fdff:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
			'fe80::1',
			'febf:ffff::1',
		);

		$outside = array(
			'1.0.0.0',
			'11.0.0.0',
			'128.0.0.0',
			'169.255.0.0',
			'172.15.255.255',
			'172.32.0.0',
			'192.169.0.0',
			'239.255.255.255',
			'2001:db7::1',
			'2001:db9::1',
			'fb00::1',
			'fe00::1',
			'fec0::1',
		);

		foreach ( $inside as $address ) {
			self::assertTrue( IpAddress::fromString( $address )->isPrivate(), $address . ' must be private/reserved' );
		}

		foreach ( $outside as $address ) {
			self::assertFalse( IpAddress::fromString( $address )->isPrivate(), $address . ' must be public' );
		}
	}
}
