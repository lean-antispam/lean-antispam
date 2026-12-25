<?php
/**
 * F2 — the manifest is the trust anchor of the update channel: nothing is applied without it.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Shared\DatasetManifest;
use PHPUnit\Framework\TestCase;

/**
 * "Unknown" must never read as "valid": every accessor answers null when the manifest says nothing.
 */
final class DatasetManifestTest extends TestCase {

	/**
	 * Payload used as the published file.
	 *
	 * @var string
	 */
	private const PAYLOAD = '{"schema":1,"entries":["one.example","two.example"]}';

	/**
	 * Hash of the payload.
	 *
	 * @return string
	 */
	private function sha(): string {
		return \hash( 'sha256', self::PAYLOAD );
	}

	/**
	 * A manifest built from a JSON string, the way the fetcher hands one over.
	 *
	 * @param array<string,mixed> $datasets Entries.
	 * @return DatasetManifest|null
	 */
	private function manifest( array $datasets ): ?DatasetManifest {
		return DatasetManifest::fromJson(
			(string) \json_encode(
				array(
					'schema'   => 1,
					'datasets' => $datasets,
				)
			)
		);
	}

	/**
	 * Entries survive parsing with hash and size intact.
	 *
	 * @return void
	 */
	public function test_a_published_entry_is_readable(): void {
		$manifest = $this->manifest(
			array(
				'tor-exit-nodes.json' => array(
					'sha256' => $this->sha(),
					'bytes'  => \strlen( self::PAYLOAD ),
				),
			)
		);

		self::assertInstanceOf( DatasetManifest::class, $manifest );
		self::assertSame( $this->sha(), $manifest->sha256( 'tor-exit-nodes.json' ) );
		self::assertSame( \strlen( self::PAYLOAD ), $manifest->bytes( 'tor-exit-nodes.json' ) );
		self::assertSame( array( 'tor-exit-nodes.json' => $this->sha() ), $manifest->entries() );
	}

	/**
	 * Garbage is not a manifest, and neither is a manifest with no usable entry.
	 *
	 * @return void
	 */
	public function test_unusable_payloads_yield_null(): void {
		self::assertNull( DatasetManifest::fromJson( '' ) );
		self::assertNull( DatasetManifest::fromJson( 'not json' ) );
		self::assertNull( DatasetManifest::fromJson( '{"schema":1}' ) );
		self::assertNull( DatasetManifest::fromJson( '{"datasets":"nope"}' ) );
		self::assertNull(
			$this->manifest(
				array(
					'broken.json' => array(
						'sha256' => 'short',
						'bytes'  => 10,
					),
				)
			)
		);
		self::assertNull(
			$this->manifest(
				array(
					'broken.json' => array(
						'sha256' => $this->sha(),
						'bytes'  => 0,
					),
				)
			)
		);
	}

	/**
	 * One broken entry must not throw away the entry that is fine.
	 *
	 * @return void
	 */
	public function test_a_bad_entry_is_skipped_and_the_rest_is_kept(): void {
		$manifest = $this->manifest(
			array(
				'broken.json'         => array( 'sha256' => 'nonsense' ),
				'tor-exit-nodes.json' => array(
					'sha256' => \strtoupper( $this->sha() ),
					'bytes'  => \strlen( self::PAYLOAD ),
				),
			)
		);

		self::assertInstanceOf( DatasetManifest::class, $manifest );
		self::assertNull( $manifest->sha256( 'broken.json' ) );
		// Upper case is normalised: the publisher's casing must not decide whether a file matches.
		self::assertSame( $this->sha(), $manifest->sha256( 'tor-exit-nodes.json' ) );
	}

	/**
	 * The payload is accepted only when both size and hash match.
	 *
	 * @return void
	 */
	public function test_only_the_exact_payload_is_accepted(): void {
		$manifest = $this->manifest(
			array(
				'tor-exit-nodes.json' => array(
					'sha256' => $this->sha(),
					'bytes'  => \strlen( self::PAYLOAD ),
				),
			)
		);

		self::assertInstanceOf( DatasetManifest::class, $manifest );
		self::assertTrue( $manifest->accepts( 'tor-exit-nodes.json', self::PAYLOAD ) );
		self::assertFalse( $manifest->accepts( 'tor-exit-nodes.json', self::PAYLOAD . ' ' ), 'a trailing byte must be refused' );
		self::assertFalse( $manifest->accepts( 'tor-exit-nodes.json', \substr( self::PAYLOAD, 0, -1 ) ), 'a truncated body must be refused' );
		self::assertFalse( $manifest->accepts( 'disposable-domains.json', self::PAYLOAD ), 'a file the manifest never mentions must be refused' );
	}

	/**
	 * A missing file is "unknown", not an empty manifest.
	 *
	 * @return void
	 */
	public function test_a_missing_file_is_unknown(): void {
		self::assertNull( DatasetManifest::fromFile( \sys_get_temp_dir() . '/antispam-manifest-that-does-not-exist.json' ) );
	}
}
