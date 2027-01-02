<?php
/**
 * Tests for the dataset updater: hash pinning, atomic swap, rollback (T9.4, T9.5, T9.18).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Shared\PackedDataset;
use AntiSpam\Shared\PackedDatasetProvider;
use PHPUnit\Framework\TestCase;

/**
 * The updater must never leave a half-written or unverified dataset in place.
 */
final class DatasetUpdaterTest extends TestCase {

	/**
	 * Temporary working directory.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Prepares a directory with one dataset and a matching manifest.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . '/antispam-updater-' . \bin2hex( \random_bytes( 4 ) );
		\mkdir( $this->dir, 0700, true );

		$payload = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'old.example' ),
			)
		);
		\file_put_contents( $this->dir . '/disposable-domains.json', $payload );
		\file_put_contents(
			$this->dir . '/manifest.json',
			(string) \json_encode(
				array(
					'schema'   => 1,
					'datasets' => array( 'disposable-domains.json' => array( 'sha256' => \hash( 'sha256', $payload ) ) ),
				)
			)
		);
	}

	/**
	 * A verified payload is applied and the manifest follows it.
	 *
	 * @return void
	 */
	public function test_apply_swaps_atomically(): void {
		$payload = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'new.example', 'other.example' ),
			)
		);
		$updater = $this->updater();

		$result = $updater->apply( 'disposable-domains.json', $payload, \hash( 'sha256', $payload ) );

		self::assertTrue( $result->isOk() );
		self::assertSame( 16, \strlen( (string) $result->unwrap() ) );
		self::assertStringContainsString( 'new.example', (string) \file_get_contents( $this->dir . '/disposable-domains.json' ) );
		self::assertTrue( $updater->hasRollback( 'disposable-domains.json' ) );
		self::assertFalse( \is_file( $this->dir . '/disposable-domains.json.new' ) );

		$manifest = \json_decode( (string) \file_get_contents( $this->dir . '/manifest.json' ), true );

		self::assertSame( \hash( 'sha256', $payload ), $manifest['datasets']['disposable-domains.json']['sha256'] );
	}

	/**
	 * A provider reading the directory after the swap sees verified new data.
	 *
	 * @return void
	 */
	public function test_provider_accepts_the_swapped_dataset(): void {
		$payload = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'fresh.example' ),
			)
		);

		$this->updater()->apply( 'disposable-domains.json', $payload, \hash( 'sha256', $payload ) );

		$provider = new JsonDatasetProvider( array( 'disposable-domains' => $this->dir . '/disposable-domains.json' ), $this->dir . '/manifest.json' );

		self::assertFalse( $provider->isDegraded() );
		self::assertTrue( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'fresh.example' ) ) );
		self::assertFalse( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'old.example' ) ) );
	}

	/**
	 * A payload with the wrong hash is refused and the old file stays untouched.
	 *
	 * @return void
	 */
	public function test_tampered_payload_is_refused(): void {
		$before = (string) \file_get_contents( $this->dir . '/disposable-domains.json' );
		$result = $this->updater()->apply( 'disposable-domains.json', '{"entries":["evil.example"]}', \hash( 'sha256', 'something-else' ) );

		self::assertTrue( $result->isErr() );
		self::assertSame( 'dataset.hash_mismatch', $result->failure()?->code() );
		self::assertSame( $before, (string) \file_get_contents( $this->dir . '/disposable-domains.json' ) );
	}

	/**
	 * A verified but structurally broken payload is refused.
	 *
	 * @return void
	 */
	public function test_corrupt_payload_is_refused(): void {
		$payload = '{"schema":1,"entries":"not-a-list"}';
		$result  = $this->updater()->apply( 'disposable-domains.json', $payload, \hash( 'sha256', $payload ) );

		self::assertSame( 'dataset.corrupt', $result->failure()?->code() );
	}

	/**
	 * Unsafe file names are refused outright (path traversal).
	 *
	 * @return void
	 */
	public function test_unsafe_file_name_is_refused(): void {
		$result = $this->updater()->apply( '../evil.json', '{"entries":["x"]}', \hash( 'sha256', '{"entries":["x"]}' ) );

		self::assertSame( 'dataset.invalid_name', $result->failure()?->code() );
	}

	/**
	 * Rollback restores the previous payload and manifest hash.
	 *
	 * @return void
	 */
	public function test_rollback_restores_previous_version(): void {
		$updater = $this->updater();
		$payload = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'new.example' ),
			)
		);

		$updater->apply( 'disposable-domains.json', $payload, \hash( 'sha256', $payload ) );
		$result = $updater->rollback( 'disposable-domains.json' );

		self::assertTrue( $result->isOk() );

		$restored = (string) \file_get_contents( $this->dir . '/disposable-domains.json' );

		self::assertStringContainsString( 'old.example', $restored );
		self::assertFalse( $updater->hasRollback( 'disposable-domains.json' ) );

		$provider = new JsonDatasetProvider( array( 'disposable-domains' => $this->dir . '/disposable-domains.json' ), $this->dir . '/manifest.json' );

		self::assertFalse( $provider->isDegraded() );
		self::assertTrue( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'old.example' ) ) );
	}

	/**
	 * Rolling back without a previous copy reports a failure.
	 *
	 * @return void
	 */
	public function test_rollback_without_previous_fails(): void {
		self::assertSame( 'dataset.no_previous', $this->updater()->rollback( 'disposable-domains.json' )->failure()?->code() );
	}

	/**
	 * K2 / ADR-276 — an applied update must rebuild the compiled pair, or detection keeps answering
	 * from the old list while the JSON and the manifest say "updated".
	 *
	 * @return void
	 */
	public function test_apply_rebuilds_the_compiled_pair_so_detection_sees_the_new_list(): void {
		$this->installCompiledPair( array( 'old.example' ) );

		$before = $this->packedProvider();

		self::assertTrue( $before->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'old.example' ) ), 'the shipped pair answers for the old list' );

		$payload = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'fresh.example', 'other.example' ),
			)
		);

		self::assertTrue( $this->updater()->apply( 'disposable-domains.json', $payload, \hash( 'sha256', $payload ) )->isOk() );

		$after = $this->packedProvider();

		self::assertFalse( $after->isDegraded() );
		self::assertTrue( $after->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'fresh.example' ) ), 'the rebuilt pair must know the domain that was just downloaded' );
		self::assertFalse( $after->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'old.example' ) ), 'and forget the one the update dropped' );

		$manifest = \json_decode( (string) \file_get_contents( $this->dir . '/manifest.json' ), true );

		foreach ( array( 'bloom', 'idx' ) as $extension ) {
			$body = (string) \file_get_contents( $this->dir . '/disposable-domains.' . $extension );

			self::assertSame(
				\hash( 'sha256', $body ),
				$manifest['datasets'][ 'disposable-domains.' . $extension ]['sha256'],
				'the manifest must pin the rebuilt .' . $extension
			);
		}
	}

	/**
	 * When the pair cannot be rebuilt the artifacts are dropped and the verified JSON answers — the
	 * slow correct answer, never a fast stale one.
	 *
	 * @return void
	 */
	public function test_a_pair_that_cannot_be_rebuilt_is_dropped_so_json_answers(): void {
		$this->installCompiledPair( array( 'old.example' ) );

		// A directory where the temp file must go makes the write fail, the way a read-only plugin
		// directory would.
		\mkdir( $this->dir . '/disposable-domains.bloom.new' );

		$payload = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'fresh.example' ),
			)
		);

		self::assertTrue( $this->updater()->apply( 'disposable-domains.json', $payload, \hash( 'sha256', $payload ) )->isOk() );

		self::assertFalse( \is_file( $this->dir . '/disposable-domains.bloom' ), 'the unbuildable bloom must be gone' );
		self::assertFalse( \is_file( $this->dir . '/disposable-domains.idx' ), 'the unbuildable index must be gone' );

		$manifest = \json_decode( (string) \file_get_contents( $this->dir . '/manifest.json' ), true );

		self::assertArrayNotHasKey( 'disposable-domains.bloom', $manifest['datasets'] );
		self::assertArrayNotHasKey( 'disposable-domains.idx', $manifest['datasets'] );

		$provider = $this->packedProvider();

		self::assertFalse( $provider->isDegraded(), 'falling back to the JSON is the supported path, not degradation' );
		self::assertTrue( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'fresh.example' ) ) );
		self::assertFalse( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'old.example' ) ) );

		\rmdir( $this->dir . '/disposable-domains.bloom.new' );
	}

	/**
	 * Rolling back restores the compiled pair too: a rollback that leaves the new `.bloom` behind would
	 * keep the bad list in charge of detection.
	 *
	 * @return void
	 */
	public function test_rollback_rebuilds_the_compiled_pair(): void {
		$this->installCompiledPair( array( 'old.example' ) );

		$updater = $this->updater();
		$payload = (string) \json_encode(
			array(
				'schema'  => 1,
				'entries' => array( 'fresh.example' ),
			)
		);

		$updater->apply( 'disposable-domains.json', $payload, \hash( 'sha256', $payload ) );
		self::assertTrue( $updater->rollback( 'disposable-domains.json' )->isOk() );

		$provider = $this->packedProvider();

		self::assertFalse( $provider->isDegraded() );
		self::assertTrue( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'old.example' ) ) );
		self::assertFalse( $provider->has( DatasetId::fromString( 'disposable-domains' ), Subject::fromDomain( 'fresh.example' ) ) );
	}

	/**
	 * Writes the compiled pair for the initial dataset and pins it in the manifest.
	 *
	 * @param list<string> $entries Entries the pair is compiled from.
	 * @return void
	 */
	private function installCompiledPair( array $entries ): void {
		$compiled = PackedDataset::compile( $entries );
		$manifest = \json_decode( (string) \file_get_contents( $this->dir . '/manifest.json' ), true );

		foreach ( array( 'bloom', 'idx' ) as $extension ) {
			\file_put_contents( $this->dir . '/disposable-domains.' . $extension, $compiled[ $extension ] );

			$manifest['datasets'][ 'disposable-domains.' . $extension ] = array(
				'sha256' => \hash( 'sha256', $compiled[ $extension ] ),
				'bytes'  => \strlen( $compiled[ $extension ] ),
			);
		}

		\file_put_contents(
			$this->dir . '/manifest.json',
			(string) \json_encode( $manifest, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_SLASHES ) . "\n"
		);
	}

	/**
	 * Provider that reads the compiled pair first and the JSON underneath, like the plugin does.
	 *
	 * @return PackedDatasetProvider
	 */
	private function packedProvider(): PackedDatasetProvider {
		return new PackedDatasetProvider(
			array(
				'disposable-domains' => array(
					'bloom' => $this->dir . '/disposable-domains.bloom',
					'idx'   => $this->dir . '/disposable-domains.idx',
				),
			),
			new JsonDatasetProvider( array( 'disposable-domains' => $this->dir . '/disposable-domains.json' ), $this->dir . '/manifest.json' ),
			$this->dir . '/manifest.json'
		);
	}

	/**
	 * Updater over the temporary directory.
	 *
	 * @return DatasetUpdater
	 */
	private function updater(): DatasetUpdater {
		return new DatasetUpdater( $this->dir, $this->dir . '/manifest.json' );
	}
}
