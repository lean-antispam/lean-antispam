<?php
/**
 * ADR-090 — the packed provider: compiled artifacts answer, JSON is the fallback that never lies.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Shared\PackedDataset;
use AntiSpam\Shared\PackedDatasetProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every test here is about the same question: when the fast path is broken, does the slow correct
 * answer still happen — or does a visitor get allowed by accident?
 */
final class PackedDatasetProviderTest extends TestCase {

	/**
	 * Scratch dataset directory.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Dataset id used by every case.
	 *
	 * @var string
	 */
	private const ID = 'packed-test';

	/**
	 * Entries the source JSON holds.
	 *
	 * @var list<string>
	 */
	private const ENTRIES = array( 'spam.example', 'junk.example', 'trash.example' );

	/**
	 * Creates a scratch directory with a JSON dataset and its compiled artifacts.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . '/antispam-packed-' . \bin2hex( \random_bytes( 6 ) );
		\mkdir( $this->dir, 0777, true );

		\file_put_contents(
			$this->dir . '/' . self::ID . '.json',
			(string) \json_encode( array( 'entries' => self::ENTRIES ) )
		);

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
	 * Writes a manifest pinning whatever is on disk right now.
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
	 * Provider over the scratch files.
	 *
	 * @return PackedDatasetProvider
	 */
	private function provider(): PackedDatasetProvider {
		return new PackedDatasetProvider(
			array(
				self::ID => array(
					'bloom' => $this->dir . '/' . self::ID . '.bloom',
					'idx'   => $this->dir . '/' . self::ID . '.idx',
				),
			),
			new JsonDatasetProvider( array( self::ID => $this->dir . '/' . self::ID . '.json' ), $this->dir . '/manifest.json' ),
			$this->dir . '/manifest.json'
		);
	}

	/**
	 * Whether the provider finds one domain.
	 *
	 * @param PackedDatasetProvider $provider Provider.
	 * @param string                $domain Domain.
	 * @return bool
	 */
	private function has( PackedDatasetProvider $provider, string $domain ): bool {
		return $provider->has( DatasetId::fromString( self::ID ), Subject::fromDomain( $domain ) );
	}

	/**
	 * The compiled path answers exactly, and the pinned hash is the version.
	 *
	 * @return void
	 */
	public function test_compiled_artifacts_answer(): void {
		$provider = $this->provider();

		foreach ( self::ENTRIES as $domain ) {
			self::assertTrue( $this->has( $provider, $domain ), $domain );
		}

		self::assertFalse( $this->has( $provider, 'clean.example' ) );
		self::assertFalse( $provider->isDegraded() );
		self::assertNotSame( 'empty', $provider->version( DatasetId::fromString( self::ID ) )->value() );
	}

	/**
	 * No artifacts (an older install, a custom build) is not an error: JSON answers, as in 1.2.
	 *
	 * @return void
	 */
	public function test_without_artifacts_the_json_answers(): void {
		\unlink( $this->dir . '/' . self::ID . '.bloom' );
		\unlink( $this->dir . '/' . self::ID . '.idx' );
		$this->writeManifest();

		$provider = $this->provider();

		self::assertTrue( $this->has( $provider, 'spam.example' ) );
		self::assertFalse( $this->has( $provider, 'clean.example' ) );
		self::assertFalse( $provider->isDegraded(), 'a build without the compiler is supported, not degraded' );
	}

	/**
	 * Bytes that do not match the manifest are refused, the JSON answers, and the failure is recorded.
	 *
	 * @return void
	 */
	public function test_tampered_artifacts_fall_back_and_report(): void {
		\file_put_contents( $this->dir . '/' . self::ID . '.idx', \str_repeat( "\x42", 64 ) );

		$provider = $this->provider();

		self::assertTrue( $this->has( $provider, 'spam.example' ) );
		self::assertTrue( $provider->isDegraded() );
		self::assertNotNull( $provider->failure() );
		self::assertSame( 'dataset.hash_mismatch', $provider->failure()->code() );
	}

	/**
	 * A truncated artifact that *is* pinned still cannot be trusted, so `open()` refuses it loudly.
	 *
	 * @return void
	 */
	public function test_a_pinned_but_truncated_artifact_falls_back_and_reports(): void {
		$bloom = (string) \file_get_contents( $this->dir . '/' . self::ID . '.bloom' );
		\file_put_contents( $this->dir . '/' . self::ID . '.bloom', \substr( $bloom, 0, PackedDataset::HEADER_BYTES ) );
		$this->writeManifest();

		$provider = $this->provider();

		self::assertTrue( $this->has( $provider, 'junk.example' ) );
		self::assertTrue( $provider->isDegraded() );
		self::assertNotNull( $provider->failure() );
		self::assertSame( 'dataset.corrupt', $provider->failure()->code() );
	}

	/**
	 * Diagnostics still read the JSON: entries are the source of truth, not the index.
	 *
	 * @return void
	 */
	public function test_entries_come_from_the_json(): void {
		$entries = array();

		foreach ( $this->provider()->entries( DatasetId::fromString( self::ID ) ) as $entry ) {
			$entries[] = $entry;
		}

		\sort( $entries );

		$expected = self::ENTRIES;
		\sort( $expected );

		self::assertSame( $expected, $entries );
	}
}
