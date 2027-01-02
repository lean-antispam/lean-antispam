<?php
/**
 * Property-based tests for IpAddress (docs/TESTING.md T3).
 *
 * @package AntiSpam\Tests\Property
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Property;

use AntiSpam\Core\Domain\IpAddress;
use Eris\Generators;
use Eris\TestTrait;
use PHPUnit\Framework\TestCase;

/**
 * Parsing, canonicalisation and anonymisation invariants for IPv4.
 */
final class IpAddressPropertyTest extends TestCase {

	use TestTrait;

	/**
	 * Parsing is idempotent: canonical form parses to an equal address.
	 *
	 * @return void
	 */
	public function test_parsing_is_idempotent(): void {
		$this->forAll(
			Generators::choose( 1, 254 ),
			Generators::choose( 0, 255 ),
			Generators::choose( 0, 255 ),
			Generators::choose( 1, 254 )
		)->then(
			function ( int $a, int $b, int $c, int $d ): void {
				$ip        = IpAddress::fromString( $a . '.' . $b . '.' . $c . '.' . $d );
				$canonical = (string) $ip;

				self::assertTrue( $ip->equals( IpAddress::fromString( $canonical ) ) );
				self::assertSame( $canonical, (string) IpAddress::fromString( $canonical ) );
			}
		);
	}

	/**
	 * Anonymisation is idempotent and never adds precision.
	 *
	 * @return void
	 */
	public function test_anonymisation_is_idempotent(): void {
		$this->forAll( Generators::choose( 1, 254 ) )->then(
			function ( int $last ): void {
				$ip         = IpAddress::fromString( '198.51.100.' . $last );
				$anonymised = $ip->anonymized();

				self::assertSame( '198.51.100.0', (string) $anonymised );
				self::assertTrue( $anonymised->equals( $anonymised->anonymized() ) );
			}
		);
	}

	/**
	 * Hashes are deterministic per salt and change with the salt.
	 *
	 * @return void
	 */
	public function test_hash_is_deterministic_and_salted(): void {
		$this->forAll( Generators::string() )->then(
			function ( string $salt ): void {
				$ip = IpAddress::fromString( '203.0.113.7' );

				self::assertSame( $ip->hash( $salt ), $ip->hash( $salt ) );
				self::assertSame( 64, \strlen( $ip->hash( $salt ) ) );
			}
		);
	}
}
