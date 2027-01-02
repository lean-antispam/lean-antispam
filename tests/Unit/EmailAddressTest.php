<?php
/**
 * Unit tests for EmailAddress (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\EmailAddress;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Normalisation, masking and hashing.
 */
final class EmailAddressTest extends TestCase {

	/**
	 * Addresses are trimmed and lowercased.
	 *
	 * @return void
	 */
	public function test_normalizes_case_and_whitespace(): void {
		$email = EmailAddress::fromString( '  User.Name+tag@Example.COM ' );

		self::assertSame( 'user.name+tag@example.com', $email->normalized() );
	}

	/**
	 * Local part and domain are split on the last "@".
	 *
	 * @return void
	 */
	public function test_splits_parts(): void {
		$email = EmailAddress::fromString( 'user@example.com' );

		self::assertSame( 'user', $email->localPart() );
		self::assertSame( 'example.com', $email->domain() );
	}

	/**
	 * Invalid addresses are rejected.
	 *
	 * @return void
	 */
	public function test_rejects_invalid_address(): void {
		self::assertFalse( EmailAddress::isValid( 'plain-address' ) );
		self::assertFalse( EmailAddress::isValid( 'user@' ) );
		self::assertFalse( EmailAddress::isValid( '' ) );

		$threw = false;

		try {
			EmailAddress::fromString( 'user@@example.com' );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * Masking keeps the first character and the domain (T14: log-safe).
	 *
	 * @return void
	 */
	public function test_masks_for_logs(): void {
		self::assertSame( 'u***@example.com', EmailAddress::fromString( 'user@example.com' )->masked() );
	}

	/**
	 * Hashes are salt-dependent and stable.
	 *
	 * @return void
	 */
	public function test_hash_is_salt_dependent(): void {
		$email = EmailAddress::fromString( 'user@example.com' );

		self::assertSame( $email->hash( 'a' ), $email->hash( 'a' ) );
		self::assertTrue( $email->hash( 'a' ) !== $email->hash( 'b' ) );
	}
}
