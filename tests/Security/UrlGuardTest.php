<?php
/**
 * T8.6 — SSRF guard corpus (docs/TESTING.md).
 *
 * @package AntiSpam\Tests\Security
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Security;

use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Support\UrlGuard;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Anything that can reach the loopback, a private range or a metadata endpoint defeats the purpose.
 */
final class UrlGuardTest extends TestCase {

	/**
	 * Hostile URLs, by intent.
	 *
	 * @return array<string,array{0:string,1:string}>
	 */
	public static function blockedUrls(): array {
		return array(
			'loopback v4'        => array( 'http://127.0.0.1/hook', 'http.private_address' ),
			'loopback v6'        => array( 'http://[::1]/hook', 'http.private_address' ),
			'private 10/8'       => array( 'http://10.0.0.5/', 'http.private_address' ),
			'private 192.168'    => array( 'http://192.168.1.1/', 'http.private_address' ),
			'metadata ip'        => array( 'http://169.254.169.254/latest/meta-data/', 'http.private_address' ),
			'localhost name'     => array( 'http://localhost:8080/', 'http.host_blocked' ),
			'internal tld'       => array( 'http://db.internal/', 'http.host_blocked' ),
			'subdomain locahost' => array( 'http://api.localhost/', 'http.host_blocked' ),
			'file scheme'        => array( 'file:///etc/passwd', 'http.scheme_not_allowed' ),
			'gopher scheme'      => array( 'gopher://127.0.0.1:6379/_INFO', 'http.scheme_not_allowed' ),
			'ftp scheme'         => array( 'ftp://example.com/x', 'http.scheme_not_allowed' ),
			'redis port'         => array( 'https://example.com:6379/', 'http.port_blocked' ),
			'mysql port'         => array( 'https://example.com:3306/', 'http.port_blocked' ),
			'no scheme'          => array( 'example.com/path', 'http.invalid_url' ),
		);
	}
	/**
	 * Every hostile URL is refused with a specific reason.
	 *
	 * @param string $url Candidate URL.
	 * @param string $reason Expected failure code.
	 * @return void
	 */
	#[DataProvider( 'blockedUrls' )]
	public function test_hostile_urls_are_refused( string $url, string $reason ): void {
		$result = ( new UrlGuard() )->check( $url );

		self::assertTrue( $result->isErr(), $url . ' must be refused.' );
		self::assertSame( $reason, $result->failure()?->code(), $url );
	}

	/**
	 * Ordinary public HTTPS URLs pass.
	 *
	 * @return void
	 */
	public function test_public_urls_are_allowed(): void {
		$guard = new UrlGuard();

		self::assertTrue( $guard->check( 'https://api.abuseipdb.com/api/v2/check' )->isOk() );
		self::assertTrue( $guard->check( 'http://example.com/webhook' )->isOk() );
	}

	/**
	 * Resolved addresses are validated too, so hostile DNS cannot smuggle a request.
	 *
	 * @return void
	 */
	public function test_resolved_addresses_are_validated(): void {
		$guard = new UrlGuard();

		self::assertTrue( $guard->checkResolved( array( '93.184.216.34' ) )->isOk() );
		self::assertSame( 'http.private_address', $guard->checkResolved( array( '93.184.216.34', '10.1.2.3' ) )->failure()?->code() );
		self::assertSame( 'http.private_address', $guard->checkResolved( array( 'fe80::1' ) )->failure()?->code() );
		self::assertSame( 'http.private_address', $guard->checkResolved( array( 'fd00::1' ) )->failure()?->code() );
		self::assertSame( 'http.no_address', $guard->checkResolved( array() )->failure()?->code() );
		self::assertSame( 'http.bad_address', $guard->checkResolved( array( 'not-an-ip' ) )->failure()?->code() );
	}

	/**
	 * Address-level policy matches intent.
	 *
	 * @return void
	 */
	public function test_address_policy(): void {
		$guard = new UrlGuard();

		self::assertFalse( $guard->allowsAddress( IpAddress::fromString( '127.0.0.1' ) ) );
		self::assertFalse( $guard->allowsAddress( IpAddress::fromString( '169.254.169.254' ) ) );
		self::assertFalse( $guard->allowsAddress( IpAddress::fromString( '172.16.0.1' ) ) );
		self::assertTrue( $guard->allowsAddress( IpAddress::fromString( '203.0.113.9' ) ) );
		self::assertTrue( $guard->allowsAddress( IpAddress::fromString( '2606:4700::1111' ) ) );
	}
}
