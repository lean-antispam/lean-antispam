<?php
/**
 * Unit tests for the hash-pinned dataset loader and the in-memory rate limiter
 * (docs/TESTING.md T2, T9.4, T9.5, T9.11).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\RateLimitKey;
use AntiSpam\Core\Domain\RateLimitPolicy;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Shared\InMemoryRateLimiter;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Tests\Support\FrozenClock;
use PHPUnit\Framework\TestCase;

/**
 * Real bundled datasets are verified against their manifest; tampering degrades instead of crashing.
 */
final class DatasetAndLimiterTest extends TestCase {

	/**
	 * Directory holding the bundled datasets.
	 */
	private const DATASET_DIR = __DIR__ . '/../../datasets';

	/**
	 * The shipped datasets load and answer real lookups.
	 *
	 * @return void
	 */
	public function test_bundled_datasets_load(): void {
		$provider = $this->provider();

		self::assertFalse( $provider->isDegraded() );
		self::assertTrue( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'mailinator.com' ) ) );
		self::assertTrue( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'guerrillamail.com' ) ) );
		self::assertFalse( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'example.com' ) ) );
		self::assertTrue( $provider->has( DatasetId::fromString( 'tor-exit-nodes' ), Subject::fromIp( IpAddress::fromString( '100.42.29.161' ) ) ) );
		self::assertFalse( $provider->has( DatasetId::fromString( 'tor-exit-nodes' ), Subject::fromIp( IpAddress::fromString( '198.51.100.24' ) ) ) );
		self::assertNotSame( 'empty', (string) $provider->version( DatasetId::fromString( 'tor-exit-nodes' ) ) );
	}

	/**
	 * A tampered dataset is refused, the provider reports the failure and answers "not listed".
	 *
	 * @return void
	 */
	public function test_tampered_dataset_is_rejected(): void {
		$dir      = $this->tempDir();
		$dataFile = $dir . '/tor-exit-nodes.json';
		$manifest = $dir . '/manifest.json';

		$original     = (string) \file_get_contents( self::DATASET_DIR . '/tor-exit-nodes.json' );
		$manifestData = array(
			'schema'   => 1,
			'datasets' => array(
				'tor-exit-nodes.json' => array(
					'sha256' => \hash( 'sha256', $original ),
					'bytes'  => \strlen( $original ),
				),
			),
		);
		\file_put_contents( $dataFile, $original . ' ' );
		\file_put_contents( $manifest, (string) \json_encode( $manifestData ) );

		$provider = new JsonDatasetProvider( array( 'tor-exit-nodes' => $dataFile ), $manifest );

		self::assertFalse( $provider->has( DatasetId::fromString( 'tor-exit-nodes' ), Subject::fromIp( IpAddress::fromString( '100.42.29.161' ) ) ) );
		self::assertTrue( $provider->isDegraded() );
		self::assertSame( 'dataset.hash_mismatch', $provider->failure()?->code() );
		self::assertSame( 'empty', (string) $provider->version( DatasetId::fromString( 'tor-exit-nodes' ) ) );
	}

	/**
	 * Missing files and missing manifests degrade with distinct reasons.
	 *
	 * @return void
	 */
	public function test_missing_file_and_unpinned_dataset_degrade(): void {
		$dir = $this->tempDir();

		$missing = new JsonDatasetProvider( array( 'tor-exit-nodes' => $dir . '/nope.json' ), $dir . '/manifest.json' );
		self::assertFalse( $missing->has( DatasetId::fromString( 'tor-exit-nodes' ), Subject::fromIp( IpAddress::fromString( '100.42.29.161' ) ) ) );
		self::assertSame( 'dataset.missing', $missing->failure()?->code() );

		$unpinned = new JsonDatasetProvider( array( 'tor-exit-nodes' => self::DATASET_DIR . '/tor-exit-nodes.json' ), $dir . '/manifest.json' );
		$unpinned->version( DatasetId::fromString( 'tor-exit-nodes' ) );
		self::assertSame( 'dataset.unpinned', $unpinned->failure()?->code() );
	}

	/**
	 * A pinned but corrupt payload degrades instead of throwing.
	 *
	 * @return void
	 */
	public function test_corrupt_payload_degrades(): void {
		$dir      = $this->tempDir();
		$dataFile = $dir . '/tor-exit-nodes.json';
		$broken   = '{"schema":1,"entries":"not-a-list"}';

		\file_put_contents( $dataFile, $broken );
		\file_put_contents(
			$dir . '/manifest.json',
			(string) \json_encode(
				array(
					'schema'   => 1,
					'datasets' => array( 'tor-exit-nodes.json' => array( 'sha256' => \hash( 'sha256', $broken ) ) ),
				)
			)
		);

		$provider = new JsonDatasetProvider( array( 'tor-exit-nodes' => $dataFile ), $dir . '/manifest.json' );

		self::assertFalse( $provider->has( DatasetId::fromString( 'tor-exit-nodes' ), Subject::fromIp( IpAddress::fromString( '100.42.29.161' ) ) ) );
		self::assertSame( 'dataset.corrupt', $provider->failure()?->code() );
	}

	/**
	 * Entries are enumerable for warm-up and diagnostics.
	 *
	 * @return void
	 */
	public function test_entries_are_enumerable(): void {
		$count = 0;

		foreach ( $this->provider()->entries( DatasetId::fromString( 'tor-exit-nodes' ) ) as $entry ) {
			self::assertTrue( IpAddress::isValid( $entry ) );
			++$count;

			if ( $count >= 5 ) {
				break;
			}
		}

		self::assertSame( 5, $count );
	}

	/**
	 * The limiter allows the configured number of events, then denies with a retry hint.
	 *
	 * @return void
	 */
	public function test_rate_limiter_bucket_math(): void {
		$clock   = new FrozenClock();
		$limiter = new InMemoryRateLimiter( $clock );
		$key     = RateLimitKey::fromSubject( Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) ), 'comment' );
		$policy  = new RateLimitPolicy( 2, 60 );

		self::assertSame( 1, $limiter->consume( $key, $policy )->remaining() );
		self::assertSame( 0, $limiter->consume( $key, $policy )->remaining() );
		self::assertFalse( $limiter->consume( $key, $policy )->isAllowed() );
		self::assertSame( 60, $limiter->consume( $key, $policy )->retryAfterSeconds() );

		$clock->advance( 61 );

		self::assertTrue( $limiter->consume( $key, $policy )->isAllowed() );
	}

	/**
	 * Buckets are independent per key.
	 *
	 * @return void
	 */
	public function test_rate_limiter_isolates_buckets(): void {
		$limiter = new InMemoryRateLimiter( new FrozenClock() );
		$policy  = new RateLimitPolicy( 1, 60 );
		$first   = RateLimitKey::fromSubject( Subject::fromIp( IpAddress::fromString( '203.0.113.7' ) ), 'comment' );
		$second  = RateLimitKey::fromSubject( Subject::fromIp( IpAddress::fromString( '203.0.113.8' ) ), 'comment' );

		self::assertTrue( $limiter->consume( $first, $policy )->isAllowed() );
		self::assertFalse( $limiter->consume( $first, $policy )->isAllowed() );
		self::assertTrue( $limiter->consume( $second, $policy )->isAllowed() );
	}

	/**
	 * Provider over the shipped datasets.
	 *
	 * @return JsonDatasetProvider
	 */
	private function provider(): JsonDatasetProvider {
		return new JsonDatasetProvider(
			array(
				'disposable-domains' => self::DATASET_DIR . '/disposable-domains.json',
				'tor-exit-nodes'     => self::DATASET_DIR . '/tor-exit-nodes.json',
			),
			self::DATASET_DIR . '/manifest.json'
		);
	}

	/**
	 * Fresh temporary directory for tampering tests.
	 *
	 * @return string
	 */
	private function tempDir(): string {
		$dir = \sys_get_temp_dir() . '/antispam-dataset-' . \bin2hex( \random_bytes( 4 ) );
		\mkdir( $dir, 0700, true );

		return $dir;
	}
}
