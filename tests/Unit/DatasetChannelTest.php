<?php
/**
 * F2 — the channel decides *whether* to download, and refuses anything that fails its hash (ADR-071).
 *
 * The acceptance list of the plan lives here because it is cheaper and more precise than on a real
 * site: opt-in off means no request at all, a disabled licence means no request at all, a hijacked
 * payload leaves the previous file intact, a 500 degrades to "yesterday's lists".
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\UrlGuard;
use AntiSpam\Platform\WordPress\Adapter\WpDatasetFetcher;
use AntiSpam\Platform\WordPress\Support\DatasetChannel;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * No network, no WordPress: the HTTP API is stubbed, the files are real, in a temp directory.
 */
final class DatasetChannelTest extends WordPressTestCase {

	/**
	 * File under test.
	 *
	 * @var string
	 */
	private const FILE = 'disposable-domains.json';

	/**
	 * What the site already has.
	 *
	 * @var string
	 */
	private const BUNDLED = '{"schema":1,"entries":["old.example"]}';

	/**
	 * What the publisher offers.
	 *
	 * @var string
	 */
	private const PUBLISHED = '{"schema":1,"entries":["new.example","other.example"]}';

	/**
	 * Temporary working directory.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Requests the stub HTTP API saw, in order.
	 *
	 * @var list<string>
	 */
	private array $requested = array();

	/**
	 * Argument arrays of those requests, in the same order.
	 *
	 * @var list<array<string,mixed>>
	 */
	private array $args = array();

	/**
	 * Per-file HTTP answers: file name => list{status, body}.
	 *
	 * @var array<string,array{int,string}>
	 */
	private array $responses = array();

	/**
	 * Builds a directory holding one bundled dataset and its manifest.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . '/antispam-channel-' . \bin2hex( \random_bytes( 4 ) );
		\mkdir( $this->dir, 0700, true );

		\file_put_contents( $this->dir . '/' . self::FILE, self::BUNDLED );
		\file_put_contents(
			$this->dir . '/manifest.json',
			(string) \json_encode(
				array(
					'schema'   => 1,
					'datasets' => array(
						self::FILE => array(
							'sha256' => \hash( 'sha256', self::BUNDLED ),
							'bytes'  => \strlen( self::BUNDLED ),
						),
					),
				)
			)
		);

		$this->requested = array();
		$this->args      = array();
		$this->responses = array();
	}

	/**
	 * Removes the working directory.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( (array) \glob( $this->dir . '/*' ) as $file ) {
			if ( \is_string( $file ) ) {
				\unlink( $file );
			}
		}

		if ( '' !== $this->dir && \is_dir( $this->dir ) ) {
			\rmdir( $this->dir );
		}

		parent::tearDown();
	}

	/**
	 * Opting out is not a policy, it is the absence of a request.
	 *
	 * @return void
	 */
	public function test_switched_off_means_no_request_at_all(): void {
		$this->stubHttp( true );

		$outcome = $this->channel( false )->sync( array( self::FILE ) );

		self::assertSame( array(), $this->requested, 'a site that never opted in must not be contacted by anything' );
		self::assertSame( DatasetChannel::REASON_INACTIVE, $outcome['reason'] );
		self::assertSame( 0, $outcome['updated'] );
	}

	/**
	 * A Free site that opted in does download: a list that stops updating is decaying protection,
	 * not a pricing tier (ADR-072). What Free does not get is the hourly cadence.
	 *
	 * @return void
	 */
	public function test_a_free_site_downloads_too(): void {
		$this->stubHttp( true );

		$outcome = $this->channel( true )->sync( array( self::FILE ) );

		self::assertSame( 1, $outcome['updated'] );
		self::assertContains( 'https://datasets.example/v1/manifest.json', $this->requested );
		self::assertSame( self::PUBLISHED, \file_get_contents( $this->dir . '/' . self::FILE ) );
	}

	/**
	 * A new hash is downloaded, verified and swapped in — and the local manifest follows it.
	 *
	 * @return void
	 */
	public function test_a_newer_published_file_is_applied(): void {
		$this->stubHttp( true );

		$outcome = $this->channel( true )->sync( array( self::FILE ) );

		self::assertSame( 1, $outcome['updated'] );
		self::assertSame( 0, $outcome['failed'] );
		self::assertSame( self::PUBLISHED, \file_get_contents( $this->dir . '/' . self::FILE ) );
		self::assertSame(
			\hash( 'sha256', self::PUBLISHED ),
			$this->localManifestEntry(),
			'the manifest must describe the file that is actually on disk'
		);
		self::assertContains( 'https://datasets.example/v1/manifest.json', $this->requested );
		self::assertContains( 'https://datasets.example/v1/' . self::FILE, $this->requested );
	}

	/**
	 * The published hash is the same as the local one: the file itself is never downloaded.
	 *
	 * @return void
	 */
	public function test_an_unchanged_file_is_not_downloaded(): void {
		$this->stubHttp( false );

		$outcome = $this->channel( true )->sync( array( self::FILE ) );

		self::assertSame( 1, $outcome['skipped'] );
		self::assertSame( 0, $outcome['updated'] );
		self::assertSame( array( 'https://datasets.example/v1/manifest.json' ), $this->requested );
		self::assertSame( self::BUNDLED, \file_get_contents( $this->dir . '/' . self::FILE ) );
	}

	/**
	 * A body that does not match its published hash is refused, and the old list survives untouched.
	 *
	 * @return void
	 */
	public function test_a_payload_that_fails_its_hash_is_refused(): void {
		$this->stubHttp( true, '{"schema":1,"entries":["tampered.example"]}' );

		$outcome = $this->channel( true )->sync( array( self::FILE ) );

		self::assertSame( 0, $outcome['updated'] );
		self::assertSame( 1, $outcome['failed'] );
		self::assertSame( 'dataset.hash_mismatch', $outcome['reason'] );
		self::assertSame( self::BUNDLED, \file_get_contents( $this->dir . '/' . self::FILE ) );
		self::assertFalse( \is_file( $this->dir . '/' . self::FILE . '.previous' ), 'nothing may be written, not even a rollback copy' );
		self::assertSame( \hash( 'sha256', self::BUNDLED ), $this->localManifestEntry() );
	}

	/**
	 * A broken server is a bad day, not an outage: the lists stay, the reason is recorded.
	 *
	 * @return void
	 */
	public function test_a_failing_server_leaves_the_lists_alone(): void {
		$this->stubHttp( true );
		$this->responses = array( 'manifest.json' => array( 500, '' ) );

		$outcome = $this->channel( true )->sync( array( self::FILE ) );

		self::assertSame( 0, $outcome['updated'] );
		self::assertSame( 'dataset.http_error', $outcome['reason'] );
		self::assertSame( self::BUNDLED, \file_get_contents( $this->dir . '/' . self::FILE ) );
	}

	/**
	 * A build with no channel configured never builds a URL, let alone a request.
	 *
	 * @return void
	 */
	public function test_without_a_base_url_nothing_is_requested(): void {
		$this->stubHttp( true );

		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DatasetUpdates, SettingValue::fromBool( true ) );

		$channel = new DatasetChannel(
			$settings,
			new WpDatasetFetcher( '', $settings, new UrlGuard(), 'test/1' ),
			$this->updater(),
			$this->dir . '/manifest.json'
		);

		$outcome = $channel->sync( array( self::FILE ) );

		self::assertSame( array(), $this->requested );
		self::assertSame( 'dataset.no_source', $outcome['reason'] );
	}

	/**
	 * A 304 means "you already have it": no body, no file request, nothing written (ADR-073).
	 *
	 * @return void
	 */
	public function test_a_not_modified_manifest_downloads_nothing(): void {
		$this->stubHttp( true );
		$this->responses[ WpDatasetFetcher::MANIFEST_FILE ] = array( 304, '' );

		$outcome = $this->channel( true )->sync( array( self::FILE ) );

		self::assertSame( array( 'https://datasets.example/v1/manifest.json' ), $this->requested );
		self::assertSame( 1, $outcome['skipped'] );
		self::assertSame( 0, $outcome['updated'] );
		self::assertSame( self::BUNDLED, \file_get_contents( $this->dir . '/' . self::FILE ) );
	}

	/**
	 * The next run asks conditionally, with the `ETag` the server gave last time.
	 *
	 * @return void
	 */
	public function test_the_next_run_sends_if_none_match(): void {
		$this->stubHttp( false );

		$this->channel( true )->sync( array( self::FILE ) );
		$this->channel( true )->sync( array( self::FILE ) );

		self::assertArrayNotHasKey( 'If-None-Match', $this->args[0]['headers'] ?? array(), 'the first run has nothing to compare against' );
		self::assertSame( '"manifest.json-v1"', $this->args[1]['headers']['If-None-Match'] ?? null );
	}

	/**
	 * The request carries a plugin version and nothing that identifies the site.
	 *
	 * @return void
	 */
	public function test_the_request_identifies_the_plugin_and_nothing_else(): void {
		$this->stubHttp( false );

		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DatasetUpdates, SettingValue::fromBool( true ) );

		$fetcher = new WpDatasetFetcher( 'https://datasets.example/v1', $settings, new UrlGuard(), 'Lean-Anti-Spam/1.2.0' );

		self::assertTrue( $fetcher->manifest()->isOk() );

		self::assertSame( 'https://datasets.example/v1/manifest.json', $this->requested[0] ?? '' );
	}

	/**
	 * Channel over the temp directory. No entitlement is passed any more: the plan decides the
	 * cadence (ADR-072), never whether a list may be refreshed.
	 *
	 * @param bool $optIn Whether the site owner opted in.
	 * @return DatasetChannel
	 */
	private function channel( bool $optIn ): DatasetChannel {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DatasetUpdates, SettingValue::fromBool( $optIn ) );

		return new DatasetChannel(
			$settings,
			new WpDatasetFetcher( 'https://datasets.example/v1', $settings, new UrlGuard(), 'Lean-Anti-Spam/1.2.0' ),
			$this->updater(),
			$this->dir . '/manifest.json'
		);
	}

	/**
	 * Updater over the temp directory.
	 *
	 * @return DatasetUpdater
	 */
	private function updater(): DatasetUpdater {
		return new DatasetUpdater( $this->dir, $this->dir . '/manifest.json' );
	}

	/**
	 * Hash the local manifest holds for the file under test.
	 *
	 * @return string
	 */
	private function localManifestEntry(): string {
		$raw      = (string) \file_get_contents( $this->dir . '/manifest.json' );
		$decoded  = \json_decode( $raw, true );
		$datasets = \is_array( $decoded ) && isset( $decoded['datasets'] ) && \is_array( $decoded['datasets'] ) ? $decoded['datasets'] : array();
		$entry    = $datasets[ self::FILE ] ?? null;

		return \is_array( $entry ) && isset( $entry['sha256'] ) && \is_string( $entry['sha256'] ) ? $entry['sha256'] : '';
	}

	/**
	 * Stubs the HTTP API.
	 *
	 * @param bool        $published Whether the remote manifest publishes a *new* hash.
	 * @param string|null $body Body served for the dataset file, when it differs from PUBLISHED.
	 * @return void
	 */
	private function stubHttp( bool $published, ?string $body = null ): void {
		$manifest = array(
			'schema'   => 1,
			'datasets' => array(
				self::FILE => array(
					'sha256' => \hash( 'sha256', $published ? self::PUBLISHED : self::BUNDLED ),
					'bytes'  => \strlen( $published ? self::PUBLISHED : self::BUNDLED ),
				),
			),
		);

		$this->responses = array(
			'manifest.json' => array( 200, (string) \json_encode( $manifest ) ),
			self::FILE      => array( 200, $body ?? self::PUBLISHED ),
		);

		Functions\when( 'wp_remote_get' )->alias(
			function ( $url, $args = array() ): array {
				$this->requested[] = (string) $url;
				$this->args[]      = \is_array( $args ) ? $args : array();

				return array( 'url' => (string) $url );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_header' )->alias(
			static function ( $response, $header = '' ): string {
				$file = \basename( \is_array( $response ) && isset( $response['url'] ) && \is_string( $response['url'] ) ? $response['url'] : '' );

				return 'etag' === \strtolower( (string) $header ) ? '"' . $file . '-v1"' : '';
			}
		);
		Functions\when( 'wp_remote_retrieve_response_code' )->alias( fn ( $response ): int => (int) $this->answer( $response, 0 ) );
		Functions\when( 'wp_remote_retrieve_body' )->alias( fn ( $response ): string => (string) $this->answer( $response, 1 ) );
	}

	/**
	 * Stubbed status or body for a response the alias above returned.
	 *
	 * @param mixed $response Stubbed response.
	 * @param int   $field 0 for status, 1 for body.
	 * @return int|string
	 */
	private function answer( $response, int $field ) {
		$url  = \is_array( $response ) && isset( $response['url'] ) && \is_string( $response['url'] ) ? $response['url'] : '';
		$file = \basename( $url );
		$pair = $this->responses[ $file ] ?? array( 404, '' );

		return $pair[ $field ];
	}
}
