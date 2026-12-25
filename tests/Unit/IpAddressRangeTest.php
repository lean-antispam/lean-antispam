<?php
/**
 * Boundary tests for the CIDR matcher the owner's rules rely on (P7.5 C1, ADR-108).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\IpAddress;
use PHPUnit\Framework\TestCase;

/**
 * A rule that is misread blocks a customer, so the boundaries are asserted rather than assumed: the
 * neighbour of every block must be outside it, and anything unparseable is refused, not guessed.
 */
final class IpAddressRangeTest extends TestCase {

	/**
	 * IPv4 boundaries: first, last, and both neighbours.
	 *
	 * @return void
	 */
	public function test_ipv4_block_boundaries(): void {
		$inside  = array( '203.0.113.0', '203.0.113.1', '203.0.113.128', '203.0.113.255' );
		$outside = array( '203.0.112.255', '203.0.114.0', '198.51.100.1' );

		foreach ( $inside as $address ) {
			self::assertTrue( IpAddress::fromString( $address )->inRange( '203.0.113.0/24' ), $address );
		}

		foreach ( $outside as $address ) {
			self::assertFalse( IpAddress::fromString( $address )->inRange( '203.0.113.0/24' ), $address );
		}
	}

	/**
	 * A /32 is exactly one address; a /0 is everything in its family.
	 *
	 * @return void
	 */
	public function test_single_address_and_everything(): void {
		self::assertTrue( IpAddress::fromString( '203.0.113.9' )->inRange( '203.0.113.9/32' ) );
		self::assertFalse( IpAddress::fromString( '203.0.113.10' )->inRange( '203.0.113.9/32' ) );
		self::assertTrue( IpAddress::fromString( '203.0.113.10' )->inRange( '0.0.0.0/0' ) );
	}

	/**
	 * Bit boundaries that are not a multiple of eight: a /25 splits the last octet.
	 *
	 * @return void
	 */
	public function test_non_octet_prefix(): void {
		self::assertTrue( IpAddress::fromString( '203.0.113.127' )->inRange( '203.0.113.0/25' ) );
		self::assertFalse( IpAddress::fromString( '203.0.113.128' )->inRange( '203.0.113.0/25' ) );
	}

	/**
	 * IPv6, including the /64 that a subscriber owns.
	 *
	 * @return void
	 */
	public function test_ipv6_block_boundaries(): void {
		self::assertTrue( IpAddress::fromString( '2001:db8:0:1::5' )->inRange( '2001:db8:0:1::/64' ) );
		self::assertFalse( IpAddress::fromString( '2001:db8:0:2::5' )->inRange( '2001:db8:0:1::/64' ) );
		self::assertTrue( IpAddress::fromString( '2001:db8:ffff::1' )->inRange( '2001:db8::/32' ) );
	}

	/**
	 * Families never match, and nothing malformed is treated as "everything".
	 *
	 * @return void
	 */
	public function test_malformed_and_mixed_families_are_refused(): void {
		$ip = IpAddress::fromString( '203.0.113.9' );

		foreach ( array( '', '/', '203.0.113.0', '203.0.113.0/', '203.0.113.0/33', 'a/24', '203.0.113.0/x', '::1/129', '  ' ) as $block ) {
			self::assertFalse( $ip->inRange( $block ), 'block "' . $block . '" must not match' );
		}

		self::assertFalse( IpAddress::fromString( '2001:db8::1' )->inRange( '203.0.113.0/24' ) );
		self::assertFalse( $ip->inRange( '2001:db8::/32' ) );
	}

	/**
	 * `isCidr()` accepts exactly what `inRange()` can understand.
	 *
	 * @return void
	 */
	public function test_is_cidr_matches_what_can_be_used(): void {
		self::assertTrue( IpAddress::isCidr( '203.0.113.0/24' ) );
		self::assertTrue( IpAddress::isCidr( '2001:db8::/32' ) );
		self::assertTrue( IpAddress::isCidr( ' 10.0.0.1/32 ' ) );
		self::assertFalse( IpAddress::isCidr( '10.0.0.0' ) );
		self::assertFalse( IpAddress::isCidr( '10.0.0.0/33' ) );
		self::assertFalse( IpAddress::isCidr( '2001:db8::/129' ) );
		self::assertFalse( IpAddress::isCidr( 'not-an-address/24' ) );
	}
}
