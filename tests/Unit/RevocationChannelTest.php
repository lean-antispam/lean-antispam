<?php
/**
 * C2 — a downloaded revocation list is only trusted when the vendor signed it (ADR-074).
 *
 * The threat is not the network, it is the update server: the manifest and the files arrive together,
 * so a hash proves "this is what the server published". For a blocklist that is enough; for revocations
 * it would hand whoever controls the server the power to switch a paying customer's extras off.
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\RevocationList;
use AntiSpam\Platform\WordPress\Adapter\WpDatasetFetcher;
use AntiSpam\Platform\WordPress\Support\DatasetChannel;
use AntiSpam\Shared\DatasetUpdater;
use AntiSpam\Shared\JsonRevocationList;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Support\UrlGuard;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * No network, no WordPress: the HTTP API is stubbed and the files are real, in a temp directory.
 */
final class RevocationChannelTest extends WordPressTestCase {

	/**
	 * Temporary working directory.
	 *
	 * @var string
	 */
	private string $dir = '';

	/**
	 * Signing secret (raw bytes).
	 *
	 * @var string
	 */
	private string $secret = '';

	/**
	 * Trusted public key, base64url.
	 *
	 * @var string
	 */
	private string $publicKey = '';

	/**
	 * Requests the stub saw.
	 *
	 * @var list<string>
	 */
	private array $requested = array();

	/**
	 * Canned bodies by file name.
	 *
	 * @var array<string,string>
	 */
	private array $bodies = array();

	/**
	 * HTTP status served for every request.
	 *
	 * @var int
	 */
	private int $status = 200;

	/**
	 * Generates a keypair and prepares a working directory.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		if ( ! \function_exists( 'sodium_crypto_sign_keypair' ) ) {
			self::markTestSkipped( 'ext-sodium is unavailable: signatures cannot be exercised here.' );
		}

		$keypair         = \sodium_crypto_sign_keypair();
		$this->secret    = \sodium_crypto_sign_secretkey( $keypair );
		$this->publicKey = $this->encode( \sodium_crypto_sign_publickey( $keypair ) );

		$this->dir = \sys_get_temp_dir() . '/antispam-revocation-' . \bin2hex( \random_bytes( 4 ) );
		\mkdir( $this->dir, 0700, true );

		$this->requested = array();
		$this->bodies    = array();
		$this->status    = 200;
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
	 * A signed list is applied, and the sequence it carried is remembered.
	 *
	 * @return void
	 */
	public function test_a_signed_list_is_applied(): void {
		$this->serve( $this->signed( 5, array( 'lic_refunded' ) ) );

		$outcome = $this->channel()->syncRevocations( $this->publicKey );

		self::assertSame( 'applied', $outcome['status'], $outcome['reason'] );
		self::assertStringContainsString( 'lic_refunded', (string) \file_get_contents( $this->dir . '/' . DatasetChannel::REVOCATION_FILE ) );
		self::assertFileExists( $this->dir . '/' . DatasetChannel::REVOCATION_FILE . '.sig' );
		self::assertSame( 5, $this->acceptedSequence() );
	}

	/**
	 * The payload is what it is; the signature is what makes it the vendor's. A body that would pass a
	 * manifest hash but carries somebody else's signature is refused (ADR-074).
	 *
	 * @return void
	 */
	public function test_a_payload_signed_by_somebody_else_is_refused(): void {
		$attacker = \sodium_crypto_sign_keypair();

		$payload   = $this->payload( 7, array( 'lic_victim' ) );
		$signature = $this->encode( \sodium_crypto_sign_detached( $payload, \sodium_crypto_sign_secretkey( $attacker ) ) );

		$this->serve(
			array(
				DatasetChannel::REVOCATION_FILE          => $payload,
				DatasetChannel::REVOCATION_FILE . '.sig' => $signature,
			)
		);

		$outcome = $this->channel()->syncRevocations( $this->publicKey );

		self::assertSame( 'refused', $outcome['status'] );
		self::assertSame( 'revocation.signature_invalid', $outcome['reason'] );
		self::assertFileDoesNotExist( $this->dir . '/' . DatasetChannel::REVOCATION_FILE );
		self::assertSame( 0, $this->acceptedSequence() );
	}

	/**
	 * A list without a signature is not a list.
	 *
	 * @return void
	 */
	public function test_an_unsigned_list_is_refused(): void {
		$this->serve(
			array(
				DatasetChannel::REVOCATION_FILE          => $this->payload( 7, array( 'lic_victim' ) ),
				DatasetChannel::REVOCATION_FILE . '.sig' => '',
			)
		);

		$outcome = $this->channel()->syncRevocations( $this->publicKey );

		self::assertSame( 'refused', $outcome['status'] );
		self::assertFileDoesNotExist( $this->dir . '/' . DatasetChannel::REVOCATION_FILE );
	}

	/**
	 * An older sequence is a replay: it would un-revoke a key that was refunded afterwards.
	 *
	 * @return void
	 */
	public function test_an_older_sequence_is_refused(): void {
		$this->serve( $this->signed( 9, array( 'lic_refunded' ) ) );
		self::assertSame( 'applied', $this->channel()->syncRevocations( $this->publicKey )['status'] );

		// A validly signed list from before the refund: the signature is good, the order is not.
		$this->serve( $this->signed( 4, array() ) );

		$outcome = $this->channel()->syncRevocations( $this->publicKey );

		self::assertSame( 'refused', $outcome['status'] );
		self::assertSame( 'revocation.replayed', $outcome['reason'] );
		self::assertStringContainsString( 'lic_refunded', (string) \file_get_contents( $this->dir . '/' . DatasetChannel::REVOCATION_FILE ) );
		self::assertSame( 9, $this->acceptedSequence() );
	}

	/**
	 * A payload with no sequence cannot be ordered, so it is not accepted.
	 *
	 * @return void
	 */
	public function test_a_list_without_a_sequence_is_refused(): void {
		$payload = (string) \json_encode(
			array(
				'schema'    => 2,
				'issued_at' => '2026-12-10T00:00:00+00:00',
				'ids'       => array( 'lic_victim' ),
			)
		);
		$this->serve(
			array(
				DatasetChannel::REVOCATION_FILE          => $payload,
				DatasetChannel::REVOCATION_FILE . '.sig' => $this->sign( $payload ),
			)
		);

		$outcome = $this->channel()->syncRevocations( $this->publicKey );

		self::assertSame( 'refused', $outcome['status'] );
		self::assertSame( 'revocation.unsequenced', $outcome['reason'] );
	}

	/**
	 * A build with no vendor key does not even ask: nothing could make the answer trustworthy.
	 *
	 * @return void
	 */
	public function test_a_build_without_a_public_key_makes_no_request(): void {
		$this->serve( $this->signed( 2, array( 'lic_victim' ) ) );

		$outcome = $this->channel()->syncRevocations( '' );

		self::assertSame( 'unknown', $outcome['status'] );
		self::assertSame( 'revocation.no_key', $outcome['reason'] );
		self::assertSame( array(), $this->requested );
	}

	/**
	 * Opting out of the channel is the absence of a request, revocations included.
	 *
	 * @return void
	 */
	public function test_switched_off_means_no_request(): void {
		$this->serve( $this->signed( 2, array( 'lic_victim' ) ) );

		$outcome = $this->channel( false )->syncRevocations( $this->publicKey );

		self::assertSame( 'unknown', $outcome['status'] );
		self::assertSame( DatasetChannel::REASON_INACTIVE, $outcome['reason'] );
		self::assertSame( array(), $this->requested );
	}

	/**
	 * The read path: a genuine downloaded list is used, and a tampered one falls back to the bundled
	 * list instead of revoking anybody (fail-open, ADR-065).
	 *
	 * @return void
	 */
	public function test_the_downloaded_list_wins_only_while_it_verifies(): void {
		$bundled = $this->dir . '/revoked-licenses.json';
		\file_put_contents(
			$bundled,
			(string) \json_encode(
				array(
					'schema'    => 2,
					'issued_at' => '2026-12-10T00:00:00+00:00',
					'sequence'  => 1,
					'ids'       => array( 'lic_bundled' ),
				)
			)
		);

		$this->serve( $this->signed( 3, array( 'lic_downloaded' ) ) );
		self::assertSame( 'applied', $this->channel()->syncRevocations( $this->publicKey )['status'] );

		$clock  = new FrozenClock( '2026-12-15T00:00:00+00:00' );
		$reader = new JsonRevocationList(
			$bundled,
			$clock,
			$this->dir . '/' . DatasetChannel::REVOCATION_FILE,
			$this->publicKey
		);

		$current = $reader->load();

		self::assertInstanceOf( RevocationList::class, $current );
		self::assertTrue( $current->isRevoked( 'lic_downloaded' ) );
		self::assertFalse( $current->isRevoked( 'lic_bundled' ) );

		// Same file, edited on disk: the signature no longer matches, so the bundled list answers.
		\file_put_contents(
			$this->dir . '/' . DatasetChannel::REVOCATION_FILE,
			(string) \json_encode(
				array(
					'schema'    => 2,
					'issued_at' => '2026-12-10T00:00:00+00:00',
					'sequence'  => 4,
					'ids'       => array( 'lic_bundled', 'lic_extra' ),
				)
			)
		);

		$fallback = ( new JsonRevocationList(
			$bundled,
			$clock,
			$this->dir . '/' . DatasetChannel::REVOCATION_FILE,
			$this->publicKey
		) )->load();

		self::assertInstanceOf( RevocationList::class, $fallback, 'the bundled list must answer' );
		self::assertTrue( $fallback->isRevoked( 'lic_bundled' ) );
		self::assertFalse( $fallback->isRevoked( 'lic_extra' ), 'a tampered file must not revoke anything' );
	}

	/**
	 * Sequence the writer recorded.
	 *
	 * @return int
	 */
	private function acceptedSequence(): int {
		$path = $this->dir . '/' . DatasetChannel::REVOCATION_FILE . '.state';

		if ( ! \is_readable( $path ) ) {
			return 0;
		}

		$decoded = \json_decode( (string) \file_get_contents( $path ), true );

		return \is_array( $decoded ) && \is_int( $decoded['sequence'] ?? null ) ? $decoded['sequence'] : 0;
	}

	/**
	 * A revocation payload.
	 *
	 * @param int          $sequence Publication number.
	 * @param list<string> $ids Revoked ids.
	 * @return string
	 */
	private function payload( int $sequence, array $ids ): string {
		return (string) \json_encode(
			array(
				'schema'    => 2,
				'issued_at' => '2026-12-10T00:00:00+00:00',
				'sequence'  => $sequence,
				'ids'       => $ids,
			)
		);
	}

	/**
	 * A payload plus the vendor signature over its exact bytes.
	 *
	 * @param int          $sequence Publication number.
	 * @param list<string> $ids Revoked ids.
	 * @return array<string,string> File name => body, ready for serve().
	 */
	private function signed( int $sequence, array $ids ): array {
		$payload = $this->payload( $sequence, $ids );

		return array(
			DatasetChannel::REVOCATION_FILE          => $payload,
			DatasetChannel::REVOCATION_FILE . '.sig' => $this->sign( $payload ),
		);
	}

	/**
	 * Channel over the temp directory.
	 *
	 * @param bool $optIn Whether the site owner opted in.
	 * @return DatasetChannel
	 */
	private function channel( bool $optIn = true ): DatasetChannel {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::DatasetUpdates, SettingValue::fromBool( $optIn ) );

		return new DatasetChannel(
			$settings,
			new WpDatasetFetcher( 'https://datasets.example/v1', $settings, new UrlGuard(), 'Lean-Anti-Spam/1.2.0' ),
			new DatasetUpdater( $this->dir, $this->dir . '/manifest.json' ),
			$this->dir . '/manifest.json'
		);
	}

	/**
	 * Stubs the HTTP API to answer from a canned set.
	 *
	 * @param array<string,string> $bodies File name => body.
	 * @return void
	 */
	private function serve( array $bodies ): void {
		$this->bodies = $bodies;

		Functions\when( 'wp_remote_get' )->alias(
			function ( $url, $args = array() ): array {
				unset( $args );
				$this->requested[] = (string) $url;

				return array( 'url' => (string) $url );
			}
		);
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $this->status );
		Functions\when( 'wp_remote_retrieve_header' )->justReturn( '' );
		Functions\when( 'wp_remote_retrieve_body' )->alias(
			function ( $response ): string {
				$file = \basename( \is_array( $response ) && isset( $response['url'] ) ? (string) $response['url'] : '' );

				return $this->bodies[ $file ] ?? '';
			}
		);
	}

	/**
	 * Signs a payload the way the publisher does.
	 *
	 * @param string $payload Exact payload bytes.
	 * @return string base64url detached signature plus a newline.
	 */
	private function sign( string $payload ): string {
		$secret = $this->secret;

		if ( '' === $secret ) {
			self::fail( 'the keypair was not generated for this test' );
		}

		return $this->encode( \sodium_crypto_sign_detached( $payload, $secret ) ) . "\n";
	}

	/**
	 * Encodes bytes as base64url without padding.
	 *
	 * @param string $bytes Raw bytes.
	 * @return string
	 */
	private function encode( string $bytes ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- test key material is binary.
		return \rtrim( \strtr( \base64_encode( $bytes ), '+/', '-_' ), '=' );
	}
}
