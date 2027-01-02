<?php
/**
 * Contract every ReputationProvider implementation must satisfy (ADR-004, ADR-270).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Tests\Support\WordPressTestCase;

/**
 * The port boundary exists to keep transport failures inside the adapter: a lookup returns a
 * Result, never an exception, and an unconfigured provider says so with a recognisable code
 * instead of inventing a verdict (ADR-270).
 */
abstract class ReputationProviderContract extends WordPressTestCase {

	/**
	 * Provider under test, with nothing configured.
	 *
	 * @return ReputationProviderInterface
	 */
	abstract protected function provider(): ReputationProviderInterface;

	/**
	 * Identity is a stable, non-empty slug: it is part of every cache key.
	 *
	 * @return void
	 */
	public function test_identity_is_stable_and_not_empty(): void {
		$provider = $this->provider();
		$first    = $provider->hashCode();

		self::assertNotSame( '', $first );
		self::assertSame( $first, $this->provider()->hashCode(), 'a fresh instance must build the same key' );
		self::assertMatchesRegularExpression( '/^[a-z0-9._:-]+$/', $first, 'identity is a slug, never a secret' );
	}

	/**
	 * No key, no verdict: the lookup fails with a `reputation.*` code the pipeline knows as benign.
	 *
	 * @return void
	 */
	public function test_an_unconfigured_provider_fails_with_a_benign_code(): void {
		$result = $this->provider()->lookup( IpAddress::fromString( '203.0.113.20' ), EmailAddress::fromString( 'user@example.com' ) );

		self::assertTrue( $result->isErr(), 'an unconfigured provider must not invent a record' );
		self::assertStringStartsWith( 'reputation.', $result->failure()?->code() ?? '' );
	}

	/**
	 * A lookup never throws and never returns a raw exception: both failure shapes are Results.
	 *
	 * @return void
	 */
	public function test_a_lookup_never_throws(): void {
		$provider = $this->provider();
		$result   = $provider->lookup( IpAddress::fromString( '10.0.0.1' ) );

		self::assertTrue( $result->isErr() || $result->isOk(), 'lookup answers a Result, not an exception' );
	}
}
