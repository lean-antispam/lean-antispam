<?php
/**
 * Unit tests for Subject, the non-identifying lookup key (docs/TESTING.md T2, T14).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Subject;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Only the hashed form may leave the site; keys must be stable and typed.
 */
final class SubjectTest extends TestCase {

	/**
	 * Each factory produces a typed key.
	 *
	 * @return void
	 */
	public function test_factories_build_typed_keys(): void {
		self::assertSame( 'ip:203.0.113.7', Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) )->key() );
		self::assertSame( 'email:user@example.com', Subject::fromEmail( EmailAddress::fromString( 'USER@example.com' ) )->key() );
		self::assertSame( 'domain:example.com', Subject::fromDomain( '  Example.COM.  ' )->key() );
		self::assertSame( 'hash:abc123', Subject::fromHash( 'abc123' )->key() );
		self::assertSame( 'domain', Subject::fromDomain( 'example.com' )->kind() );
		self::assertSame( 'example.com', Subject::fromDomain( 'example.com' )->value() );
	}

	/**
	 * Hashes are salt-dependent and never equal the raw value.
	 *
	 * @return void
	 */
	public function test_hash_is_salt_dependent(): void {
		$subject = Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) );

		self::assertSame( $subject->hash( 'salt-a' ), $subject->hash( 'salt-a' ) );
		self::assertTrue( $subject->hash( 'salt-a' ) !== $subject->hash( 'salt-b' ) );
		self::assertFalse( \str_contains( $subject->hash( 'salt-a' ), '203.0.113.7' ) );
		self::assertSame( 64, \strlen( $subject->hash( 'salt-a' ) ) );
	}

	/**
	 * Equality follows the key, and empty values are rejected.
	 *
	 * @return void
	 */
	public function test_equality_and_validation(): void {
		self::assertTrue( Subject::fromDomain( 'example.com' )->equals( Subject::fromDomain( 'EXAMPLE.com' ) ) );
		self::assertFalse( Subject::fromDomain( 'example.com' )->equals( Subject::fromDomain( 'example.org' ) ) );

		$threw = false;

		try {
			Subject::fromDomain( '' );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}
}
