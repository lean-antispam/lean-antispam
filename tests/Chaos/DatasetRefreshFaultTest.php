<?php
/**
 * T9.19 — the dataset channel under the paid (hourly) cadence (docs/TESTING-FREE-PAID.md GAP-7).
 *
 * The unit suite proves one failing refresh leaves the lists alone. What it cannot prove is what the
 * hourly job does when the upstream is broken *all day*: 24 ticks of 500s, a tampered payload inside
 * a live manifest, and an unwritable directory — none of them may lose yesterday's lists, and none of
 * them may turn into a retry storm.
 *
 * @package AntiSpam\Tests\Chaos
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Chaos;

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
 * A day of hourly refreshes against a broken upstream.
 */
final class DatasetRefreshFaultTest extends WordPressTestCase {

	/**
	 * File under test.
	 */
	private const FILE = 'tor-exit-nodes.json';

	/**
	 * What the site already has on disk.
	 */
	private const BUNDLED = '{"schema":1,"entries":["185.220.101.1"]}';

	/**
	 * What the publisher offers.
	 */
	private const PUBLISHED = '{"schema":1,"entries":["185.220.101.2","185.220.101.3"]}';

	/**
	 * Hourly ticks in a day — the paid cadence from `Cron::RECURRENCE_PRIORITY`.
	 */
	private const TICKS = 24;

	/**
	 * Temporary working directory.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * URLs the stubbed HTTP API was asked for.
	 *
	 * @var list<string>
	 */
	private array $requested = array();

	/**
	 * Per-file answers: file name => list{status, body}.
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

		$this->dir = \sys_get_temp_dir() . '/antispam-chaos-' . \bin2hex( \random_bytes( 4 ) );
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
		$this->responses = array();
	}

	/**
	 * Removes the working directory.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( (array) \glob( $this->dir . '/*' ) as $file ) {
			if ( \is_string( $file ) && \is_file( $file ) ) {
				\unlink( $file );
			}
		}

		if ( '' !== $this->dir && \is_dir( $this->dir ) ) {
			\rmdir( $this->dir );
		}

		parent::tearDown();
	}

	/**
	 * A day of 500s: the lists survive every tick, and each tick costs exactly one request — no retry
	 * storm from the hourly job.
	 *
	 * @return void
	 */
	public function test_a_day_of_hourly_500s_never_touches_the_lists(): void {
		$this->stubHttp();
		$this->responses[ WpDatasetFetcher::MANIFEST_FILE ] = array( 500, '' );

		for ( $tick = 0; $tick < self::TICKS; $tick++ ) {
			$outcome = $this->channel()->sync( array( self::FILE ) );

			self::assertSame( 0, $outcome['updated'], 'tick ' . $tick );
			self::assertSame( 'dataset.http_error', $outcome['reason'], 'tick ' . $tick );
		}

		self::assertCount( self::TICKS, $this->requested, 'one manifest request per tick, never a retry loop' );
		self::assertSame( self::BUNDLED, \file_get_contents( $this->dir . '/' . self::FILE ) );
		self::assertFalse( \is_file( $this->dir . '/' . self::FILE . '.previous' ), 'a failed refresh writes nothing at all' );
	}

	/**
	 * A tampered payload inside a live manifest is refused at the hourly cadence too, and the very
	 * next good tick still applies.
	 *
	 * @return void
	 */
	public function test_tampering_degrades_to_the_old_list_and_recovers_next_tick(): void {
		$this->stubHttp( '{"schema":1,"entries":["tampered.example"]}' );

		$tampered = $this->channel()->sync( array( self::FILE ) );

		self::assertSame( 0, $tampered['updated'] );
		self::assertSame( 'dataset.hash_mismatch', $tampered['reason'] );
		self::assertSame( self::BUNDLED, \file_get_contents( $this->dir . '/' . self::FILE ) );
		self::assertCount( 2, $this->requested, 'manifest + one refused payload, nothing more' );

		$this->requested = array();
		$this->stubHttp();

		$recovered = $this->channel()->sync( array( self::FILE ) );

		self::assertSame( 1, $recovered['updated'] );
		self::assertSame( self::PUBLISHED, \file_get_contents( $this->dir . '/' . self::FILE ) );
	}

	/**
	 * An unwritable datasets directory (the disk-full case) keeps the old file and reports the
	 * failure instead of throwing, so the next tick — and the request that triggered it — still runs.
	 *
	 * @return void
	 */
	public function test_an_unwritable_directory_keeps_the_old_list(): void {
		$this->stubHttp();

		$updater = new DatasetUpdater( $this->dir . '/missing', $this->dir . '/manifest.json' );
		$channel = new DatasetChannel(
			$this->settings(),
			new WpDatasetFetcher( 'https://datasets.example/v1', $this->settings(), new UrlGuard(), 'Lean-Anti-Spam/1.2.0' ),
			$updater,
			$this->dir . '/manifest.json'
		);

		$outcome = $this->suppressing_warnings(
			static fn (): array => $channel->sync( array( self::FILE ) )
		);

		self::assertSame( 0, $outcome['updated'] );
		self::assertSame( 1, $outcome['failed'] );
		self::assertSame( 'dataset.unwritable', $outcome['reason'] );
		self::assertSame( self::BUNDLED, \file_get_contents( $this->dir . '/' . self::FILE ) );
		self::assertSame( \hash( 'sha256', self::BUNDLED ), $this->localManifestEntry() );
	}

	/**
	 * Runs an action with PHP warnings swallowed: a full disk is *supposed* to emit one, and the
	 * warning is the behaviour under test rather than a failure. `@` is banned by the architecture
	 * suite, so the handler is scoped to the call and restored even if it throws.
	 *
	 * @param callable $action Action to run.
	 * @return mixed
	 */
	private function suppressing_warnings( callable $action ) {
		\set_error_handler( static fn (): bool => true );

		try {
			return $action();
		} finally {
			\restore_error_handler();
		}
	}

	/**
	 * Channel over the temp directory.
	 *
	 * @return DatasetChannel
	 */
	private function channel(): DatasetChannel {
		$settings = $this->settings();

		return new DatasetChannel(
			$settings,
			new WpDatasetFetcher( 'https://datasets.example/v1', $settings, new UrlGuard(), 'Lean-Anti-Spam/1.2.0' ),
			new DatasetUpdater( $this->dir, $this->dir . '/manifest.json' ),
			$this->dir . '/manifest.json'
		);
	}

	/**
	 * Settings with the update channel opted in.
	 *
	 * @return InMemorySettingsRepository
	 */
	private function settings(): InMemorySettingsRepository {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DatasetUpdates, SettingValue::fromBool( true ) );

		return $settings;
	}

	/**
	 * Hash the local manifest holds for the file under test.
	 *
	 * @return string
	 */
	private function localManifestEntry(): string {
		$decoded  = \json_decode( (string) \file_get_contents( $this->dir . '/manifest.json' ), true );
		$datasets = \is_array( $decoded ) && isset( $decoded['datasets'] ) && \is_array( $decoded['datasets'] ) ? $decoded['datasets'] : array();
		$entry    = $datasets[ self::FILE ] ?? null;

		return \is_array( $entry ) && isset( $entry['sha256'] ) && \is_string( $entry['sha256'] ) ? $entry['sha256'] : '';
	}

	/**
	 * Stubs the HTTP API with a manifest publishing a new hash.
	 *
	 * @param string|null $body Body served for the dataset file, when it differs from PUBLISHED.
	 * @return void
	 */
	private function stubHttp( ?string $body = null ): void {
		$manifest = array(
			'schema'   => 1,
			'datasets' => array(
				self::FILE => array(
					'sha256' => \hash( 'sha256', self::PUBLISHED ),
					'bytes'  => \strlen( self::PUBLISHED ),
				),
			),
		);

		$this->responses = array(
			WpDatasetFetcher::MANIFEST_FILE => array( 200, (string) \json_encode( $manifest ) ),
			self::FILE                      => array( 200, $body ?? self::PUBLISHED ),
		);

		Functions\when( 'wp_remote_get' )->alias(
			function ( $url, $args = array() ): array {
				unset( $args );
				$this->requested[] = (string) $url;

				return array( 'url' => (string) $url );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		Functions\when( 'wp_remote_retrieve_response_code' )->alias(
			fn ( $response ): int => (int) $this->answer( $response, 0 )
		);
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			fn ( $response ): string => (string) $this->answer( $response, 1 )
		);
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
