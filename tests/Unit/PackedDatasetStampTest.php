<?php
/**
 * ADR-091 — the stamp and the object cache: skip the hash, never skip the truth.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Shared\ArtifactCacheInterface;
use AntiSpam\Shared\DatasetStampInterface;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Shared\PackedDataset;
use AntiSpam\Shared\PackedDatasetProvider;
use PHPUnit\Framework\TestCase;

/**
 * The stamp is an optimisation with one honest hole — a file changed without changing its size or mtime
 * — and these tests name that hole instead of pretending it is not there.
 */
final class PackedDatasetStampTest extends TestCase {

	/**
	 * Dataset id used by every case.
	 *
	 * @var string
	 */
	private const ID = 'stamp-test';

	/**
	 * Entries the JSON holds.
	 *
	 * @var list<string>
	 */
	private const ENTRIES = array( 'spam.example', 'junk.example' );

	/**
	 * Scratch directory.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Builds a scratch dataset with its compiled artifacts.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . '/antispam-stamp-' . \bin2hex( \random_bytes( 6 ) );
		\mkdir( $this->dir, 0777, true );

		\file_put_contents( $this->dir . '/' . self::ID . '.json', (string) \json_encode( array( 'entries' => self::ENTRIES ) ) );

		$packed = PackedDataset::compile( self::ENTRIES );

		\file_put_contents( $this->dir . '/' . self::ID . '.bloom', $packed['bloom'] );
		\file_put_contents( $this->dir . '/' . self::ID . '.idx', $packed['idx'] );

		$this->writeManifest();
	}

	/**
	 * Removes the scratch directory.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if ( '' !== $this->dir && \is_dir( $this->dir ) ) {
			foreach ( (array) \glob( $this->dir . '/*' ) as $file ) {
				if ( \is_string( $file ) ) {
					\unlink( $file );
				}
			}

			\rmdir( $this->dir );
		}

		parent::tearDown();
	}

	/**
	 * Pins whatever is on disk right now.
	 *
	 * @return void
	 */
	private function writeManifest(): void {
		$entries = array();

		foreach ( (array) \glob( $this->dir . '/*' ) as $file ) {
			if ( ! \is_string( $file ) || 'manifest.json' === \basename( $file ) ) {
				continue;
			}

			$entries[ \basename( $file ) ] = array(
				'sha256' => (string) \hash_file( 'sha256', $file ),
				'bytes'  => (int) \filesize( $file ),
			);
		}

		\file_put_contents(
			$this->dir . '/manifest.json',
			(string) \json_encode(
				array(
					'schema'   => 1,
					'datasets' => $entries,
				)
			)
		);
	}

	/**
	 * A stamp that answers from memory and records what it was asked.
	 *
	 * @param array<string,string>     $answers File name => sha256 it claims.
	 * @param \ArrayObject<int,string> $asked Receives the names that were verified.
	 * @return DatasetStampInterface
	 */
	private function stamp( array $answers, \ArrayObject $asked ): DatasetStampInterface {
		return new class( $answers, $asked ) implements DatasetStampInterface {
			/**
			 * Builds the double.
			 *
			 * @param array<string,string>     $answers Claims.
			 * @param \ArrayObject<int,string> $asked Call log.
			 */
			public function __construct( private readonly array $answers, private readonly \ArrayObject $asked ) {
			}

			/**
			 * Claims whatever the test told it to.
			 *
			 * @param string $name File name.
			 * @param int    $modifiedAt Mtime.
			 * @param int    $bytes Size.
			 * @return string|null
			 */
			public function verified( string $name, int $modifiedAt, int $bytes ): ?string {
				unset( $modifiedAt, $bytes );

				$this->asked->append( $name );

				return $this->answers[ $name ] ?? null;
			}

			/**
			 * Remembers nothing: a test asserts through `$asked` and the provider's behaviour.
			 *
			 * @param string $name File name.
			 * @param int    $modifiedAt Mtime.
			 * @param int    $bytes Size.
			 * @param string $sha256 Hash.
			 * @return void
			 */
			public function remember( string $name, int $modifiedAt, int $bytes, string $sha256 ): void {
				unset( $name, $modifiedAt, $bytes, $sha256 );
			}
		};
	}

	/**
	 * Records what the provider asked the cache.
	 *
	 * @param \ArrayObject<string,string> $store Backing map.
	 * @param \ArrayObject<int,string>    $reads Receives the keys that were read.
	 * @return ArtifactCacheInterface
	 */
	private function cache( \ArrayObject $store, \ArrayObject $reads ): ArtifactCacheInterface {
		return new class( $store, $reads ) implements ArtifactCacheInterface {
			/**
			 * Builds the double.
			 *
			 * @param \ArrayObject<string,string> $store Backing map.
			 * @param \ArrayObject<int,string>    $reads Key log.
			 */
			public function __construct( private \ArrayObject $store, private readonly \ArrayObject $reads ) {
			}

			/**
			 * Reads a key.
			 *
			 * @param string $key Key.
			 * @return string|null
			 */
			public function get( string $key ): ?string {
				$this->reads->append( $key );

				return $this->store[ $key ] ?? null;
			}

			/**
			 * Writes a key.
			 *
			 * @param string $key Key.
			 * @param string $bytes Bytes.
			 * @return void
			 */
			public function put( string $key, string $bytes ): void {
				$this->store[ $key ] = $bytes;
			}
		};
	}

	/**
	 * Provider over the scratch files, with the given collaborators.
	 *
	 * @param DatasetStampInterface|null  $stamp Stamp.
	 * @param ArtifactCacheInterface|null $cache Cache.
	 * @return PackedDatasetProvider
	 */
	private function provider( ?DatasetStampInterface $stamp = null, ?ArtifactCacheInterface $cache = null ): PackedDatasetProvider {
		return new PackedDatasetProvider(
			array(
				self::ID => array(
					'bloom' => $this->dir . '/' . self::ID . '.bloom',
					'idx'   => $this->dir . '/' . self::ID . '.idx',
				),
			),
			new JsonDatasetProvider( array( self::ID => $this->dir . '/' . self::ID . '.json' ), $this->dir . '/manifest.json' ),
			$this->dir . '/manifest.json',
			$stamp,
			$cache
		);
	}

	/**
	 * Membership through the provider.
	 *
	 * @param PackedDatasetProvider $provider Provider.
	 * @param string                $domain Domain.
	 * @return bool
	 */
	private function has( PackedDatasetProvider $provider, string $domain ): bool {
		return $provider->has( DatasetId::fromString( self::ID ), Subject::fromDomain( $domain ) );
	}

	/**
	 * A stamp that names the manifest hash is believed — which is the point, and the documented hole:
	 * the bytes are used without hashing, even when they no longer match.
	 *
	 * @return void
	 */
	public function test_a_matching_stamp_skips_the_hash(): void {
		$manifest = (string) \json_decode( (string) \file_get_contents( $this->dir . '/manifest.json' ), true )['datasets'][ self::ID . '.idx' ]['sha256'];

		$asked = new \ArrayObject();
		$stamp = $this->stamp(
			array(
				self::ID . '.bloom' => (string) \json_decode( (string) \file_get_contents( $this->dir . '/manifest.json' ), true )['datasets'][ self::ID . '.bloom' ]['sha256'],
				self::ID . '.idx'   => $manifest,
			),
			$asked
		);

		// Both artifacts replaced by a list the manifest does not describe: only an unhashed read can
		// still answer from them, which is exactly what the stamp is for.
		$evil = PackedDataset::compile( array( 'evil.example' ) );

		\file_put_contents( $this->dir . '/' . self::ID . '.bloom', $evil['bloom'] );
		\file_put_contents( $this->dir . '/' . self::ID . '.idx', $evil['idx'] );

		$provider = $this->provider( $stamp );

		self::assertTrue( $this->has( $provider, 'evil.example' ), 'the stamped bytes were used as-is' );
		self::assertFalse( $this->has( $provider, 'spam.example' ) );
		self::assertContains( self::ID . '.bloom', $asked->getArrayCopy() );
		self::assertContains( self::ID . '.idx', $asked->getArrayCopy() );
	}

	/**
	 * A stamp that disagrees with the manifest is ignored, the file is hashed, and the mismatch is
	 * reported — the honest half of the same mechanism.
	 *
	 * @return void
	 */
	public function test_a_disagreeing_stamp_leads_to_hashing_and_a_reported_mismatch(): void {
		\file_put_contents( $this->dir . '/' . self::ID . '.idx', \str_repeat( "\x11", 32 ) );

		$asked = new \ArrayObject();
		$stamp = $this->stamp(
			array(
				self::ID . '.bloom' => (string) \hash_file( 'sha256', $this->dir . '/' . self::ID . '.bloom' ),
				self::ID . '.idx'   => \str_repeat( 'f', 64 ),
			),
			$asked
		);

		$provider = $this->provider( $stamp );

		self::assertTrue( $this->has( $provider, 'spam.example' ), 'the JSON fallback still answers' );
		self::assertTrue( $provider->isDegraded() );
		self::assertNotNull( $provider->failure() );
		self::assertSame( 'dataset.hash_mismatch', $provider->failure()->code() );
	}

	/**
	 * The cache key carries the manifest hash, and a cached artifact is served without touching the disk.
	 *
	 * @return void
	 */
	public function test_a_cached_artifact_answers_from_the_pool(): void {
		$packed = PackedDataset::compile( self::ENTRIES );

		$manifestJson = (string) \json_decode( (string) \file_get_contents( $this->dir . '/manifest.json' ), true )['datasets'][ self::ID . '.bloom' ]['sha256'];
		$key          = self::ID . '.bloom:' . \substr( $manifestJson, 0, 16 );

		$store = new \ArrayObject( array( $key => $packed['bloom'] ) );
		$reads = new \ArrayObject();
		$cache = $this->cache( $store, $reads );

		$provider = $this->provider( null, $cache );

		self::assertTrue( $this->has( $provider, 'spam.example' ) );
		self::assertContains( $key, $reads->getArrayCopy(), 'the versioned key is what the provider asks for' );
	}
}
