<?php
/**
 * F2 — the update channel on a real WordPress: the opt-in switch, the licence gate and the real
 * HTTP stack (stubbed at `pre_http_request`, so no request leaves the machine).
 *
 * The unit suite proves the decisions; what it cannot prove is that `PlatformBootstrap` wires them —
 * that a site which never opted in really makes *no* request, and that a downloaded list really
 * replaces the file the provider reads (and the manifest it verifies against).
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Integration;

use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\UrlGuard;
use AntiSpam\Platform\WordPress\Adapter\WpDatasetFetcher;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;
use AntiSpam\Platform\WordPress\PlatformBootstrap;
use AntiSpam\Platform\WordPress\Support\DatasetChannel;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Shared\JsonDatasetProvider;
use AntiSpam\Core\Domain\DatasetId;

/**
 * No entitlement may translate into a network call, and a paid one must produce a verified swap.
 */
final class DatasetChannelTest extends WordPressTestCase {

	/**
	 * File under test.
	 */
	private const FILE = 'disposable-domains.json';

	/**
	 * What the publisher offers.
	 */
	private const PUBLISHED = '{"schema":1,"entries":["fresh.example","fresher.example"]}';

	/**
	 * Temporary copy of the datasets directory (the plugin's own copy is never written to).
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * URLs the HTTP stack was asked for.
	 *
	 * @var list<string>
	 */
	private array $requested = array();

	/**
	 * Last `antispam_datasets_refreshed` payload.
	 *
	 * @var array<string,mixed>
	 */
	private array $event = array();

	/**
	 * Canned bodies by file name.
	 *
	 * @var array<string,string>
	 */
	private array $bodies = array();

	/**
	 * Status served for every request.
	 *
	 * @var int
	 */
	private int $status = 200;

	/**
	 * Copies the shipped datasets aside and intercepts HTTP.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();

		$this->dir = \sys_get_temp_dir() . '/antispam-channel-int-' . \bin2hex( \random_bytes( 4 ) );
		\mkdir( $this->dir, 0700, true );

		foreach ( array( self::FILE, 'tor-exit-nodes.json', 'manifest.json' ) as $file ) {
			\copy( ANTISPAM_ROOT . '/datasets/' . $file, $this->dir . '/' . $file );
		}

		$this->requested = array();
		$this->event     = array();

		\add_filter( 'pre_http_request', array( $this, 'intercept' ), 10, 3 );
		\add_action(
			'antispam_datasets_refreshed',
			function ( $payload ): void {
				$this->event = \is_array( $payload ) ? $payload : array();
			},
			10,
			1
		);
	}

	/**
	 * Removes the temporary directory.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		foreach ( (array) \glob( $this->dir . '/*' ) as $file ) {
			if ( \is_string( $file ) && \is_file( $file ) ) {
				\unlink( $file );
			}
		}

		if ( '' !== $this->dir && \is_dir( $this->dir ) ) {
			\rmdir( $this->dir );
		}

		parent::tear_down();
	}

	/**
	 * The default install: nobody opted in, so nothing is contacted.
	 *
	 * @return void
	 */
	public function test_a_fresh_install_makes_no_request(): void {
		PlatformBootstrap::refreshDatasets();

		self::assertSame( array(), $this->requested, 'a default install must make no network call at all' );
		self::assertSame( 'channel.inactive', $this->event['channel'] ?? null );
		self::assertSame( 0, $this->event['updated'] ?? -1 );
		// Revocations are part of the same job, and the same rule applies: no opt-in, no request
		// (ADR-074). The signed-list path itself is unit-tested; here only the wiring matters.
		self::assertSame( 'unknown', $this->event['revocations'] ?? null );
	}

	/**
	 * Opting in without a configured channel is still no request: the build has no update server, so
	 * there is no URL to call (ADR-072 gates the channel on the opt-in alone, not on the plan).
	 *
	 * @return void
	 */
	public function test_opting_in_without_a_server_still_fetches_nothing(): void {
		( new WpSettingsRepository() )->set( SettingKey::DatasetUpdates, SettingValue::fromBool( true ) );

		PlatformBootstrap::refreshDatasets();

		self::assertSame( array(), $this->requested );
		self::assertSame( 'dataset.no_source', $this->event['channel'] ?? null );
	}

	/**
	 * The paid path on the real HTTP stack: manifest, payload, hash check, atomic swap.
	 *
	 * @return void
	 */
	public function test_a_paid_site_downloads_and_applies_a_newer_list(): void {
		$manifest = (string) \json_encode(
			array(
				'schema'   => 1,
				'datasets' => array(
					self::FILE => array(
						'sha256' => \hash( 'sha256', self::PUBLISHED ),
						'bytes'  => \strlen( self::PUBLISHED ),
					),
				),
			)
		);

		$this->serve(
			array(
				'manifest.json' => $manifest,
				self::FILE      => self::PUBLISHED,
			)
		);

		$outcome = $this->channel( true )->sync( array( self::FILE ) );

		self::assertSame( 1, $outcome['updated'], 'the published list must be applied' );
		self::assertSame( 0, $outcome['failed'] );
		self::assertSame( self::PUBLISHED, \file_get_contents( $this->dir . '/' . self::FILE ) );
		self::assertContains( 'https://datasets.example/v1/manifest.json', $this->requested );
		self::assertContains( 'https://datasets.example/v1/' . self::FILE, $this->requested );

		// The provider the plugin actually uses now reads the fresh file and verifies it.
		$provider = new JsonDatasetProvider(
			array( 'disposable-domains' => $this->dir . '/' . self::FILE ),
			$this->dir . '/manifest.json'
		);
		$version  = $provider->version( DatasetId::fromString( 'disposable-domains' ) );

		self::assertSame( \substr( \hash( 'sha256', self::PUBLISHED ), 0, 16 ), $version->value() );
		self::assertFalse( $provider->isDegraded() );
	}

	/**
	 * A 500 from the publisher is a logged non-event: the site keeps the list it has.
	 *
	 * @return void
	 */
	public function test_a_broken_server_leaves_the_list_in_place(): void {
		$before = (string) \file_get_contents( $this->dir . '/' . self::FILE );

		$this->serve( array( 'manifest.json' => '' ), 500 );

		$outcome = $this->channel( true )->sync( array( self::FILE ) );

		self::assertSame( 0, $outcome['updated'] );
		self::assertSame( 'dataset.http_error', $outcome['reason'] );
		self::assertSame( $before, \file_get_contents( $this->dir . '/' . self::FILE ) );
	}

	/**
	 * Channel over the temporary copy, with a paying entitlement.
	 *
	 * @param bool $optIn Whether the site owner opted in.
	 * @return DatasetChannel
	 */
	private function channel( bool $optIn ): DatasetChannel {
		$settings = new WpSettingsRepository();
		$settings->set( SettingKey::DatasetUpdates, SettingValue::fromBool( $optIn ) );

		return new DatasetChannel(
			$settings,
			new WpDatasetFetcher( 'https://datasets.example/v1', $settings, new UrlGuard(), 'Lean-Anti-Spam/1.2.0' ),
			new DatasetUpdater( $this->dir, $this->dir . '/manifest.json' ),
			$this->dir . '/manifest.json'
		);
	}

	/**
	 * Serves canned bodies by file name.
	 *
	 * @param array<string,string> $bodies File name => body.
	 * @param int                  $status Status for every answer.
	 * @return void
	 */
	private function serve( array $bodies, int $status = 200 ): void {
		$this->bodies = $bodies;
		$this->status = $status;
	}

	/**
	 * `pre_http_request` handler: records the URL and answers from the canned set.
	 *
	 * @param mixed               $pre False to let WordPress continue.
	 * @param array<string,mixed> $args Request args.
	 * @param string              $url Requested URL.
	 * @return array<string,mixed>|false
	 */
	public function intercept( $pre, $args, $url ) {
		unset( $args );

		if ( false !== $pre ) {
			return $pre;
		}

		$this->requested[] = $url;

		$file = \basename( (string) \parse_url( $url, \PHP_URL_PATH ) );

		return array(
			'headers'  => array(),
			'body'     => $this->bodies[ $file ] ?? '',
			'response' => array(
				'code'    => $this->status,
				'message' => 200 === $this->status ? 'OK' : 'Error',
			),
			'cookies'  => array(),
			'filename' => null,
		);
	}
}
