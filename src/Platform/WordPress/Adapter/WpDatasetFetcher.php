<?php
/**
 * Downloads dataset files from a static server — the opt-in update channel (F2).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Support\Result;
use AntiSpam\Core\Support\UrlGuard;

/**
 * What leaves the site: the plugin version in a `User-Agent` header and the file name. No site URL,
 * no licence key, no identifier — the server is static, and the channel must stay compatible with
 * the "no visitor data leaves the site" promise (ADR-001).
 *
 * What comes back is never trusted: every payload is checked against the manifest before
 * {@see \AntiSpam\Shared\DatasetUpdater} is allowed to touch a file, and every failure is a
 * `Result::err` — the cron job must fail open, never throw (ADR-010).
 */
final class WpDatasetFetcher {

	/**
	 * Manifest file name at the root of the channel.
	 */
	public const MANIFEST_FILE = 'manifest.json';

	/**
	 * Largest dataset a site accepts, in bytes.
	 */
	public const MAX_BYTES = 4194304;

	/**
	 * Largest manifest a site accepts, in bytes.
	 */
	public const MAX_MANIFEST_BYTES = 262144;

	/**
	 * Option holding the last `ETag` seen per file.
	 *
	 * Written from the cron job only, and only when the value changed: a daily 304 costs a header
	 * instead of a megabyte of list (ADR-073).
	 */
	public const ETAG_OPTION = 'antispam_dataset_etags';

	/**
	 * Path of the licensed endpoint, relative to the channel root (ADR-114).
	 */
	public const LICENCED_PATH = 'licence/datasets';

	/**
	 * Builds the fetcher.
	 *
	 * @param string                      $baseUrl Channel root, e.g. "https://datasets.example/v1". Empty disables it.
	 * @param SettingsRepositoryInterface $settings Settings port, read for the remote timeout.
	 * @param UrlGuard                    $guard SSRF guard applied to every URL before the request.
	 * @param string                      $userAgent What the server learns: the plugin version only.
	 */
	public function __construct(
		private readonly string $baseUrl,
		private readonly SettingsRepositoryInterface $settings,
		private readonly UrlGuard $guard = new UrlGuard(),
		private readonly string $userAgent = 'Lean-Anti-Spam'
	) {
	}

	/**
	 * Downloads the published manifest.
	 *
	 * @return Result<string> Raw body, or an empty string when the server answered 304.
	 */
	public function manifest(): Result {
		return $this->get( self::MANIFEST_FILE, self::MAX_MANIFEST_BYTES );
	}

	/**
	 * Downloads one dataset payload.
	 *
	 * @param string $fileName File name inside the channel, e.g. "tor-exit-nodes.json".
	 * @return Result<string> Raw body, or an empty string when the server answered 304.
	 */
	public function file( string $fileName ): Result {
		return $this->get( $fileName, self::MAX_BYTES );
	}

	/**
	 * Downloads one dataset through the licensed endpoint (ADR-114).
	 *
	 * The only request this plugin makes that carries the licence key, and it is made only when the
	 * owner opted into the update channel and the add-on supplied a key. What the vendor learns is the
	 * key and a public file name — the same two things a purchase already says.
	 *
	 * @param string $licenceKey Key stored on this site, verified by the vendor's server.
	 * @param string $fileName Dataset file name inside the channel.
	 * @return Result<array{payload:string,signature:string,sha256:string}> Payload plus its detached signature.
	 */
	public function licenced( string $licenceKey, string $fileName ): Result {
		if ( 1 !== \preg_match( '/^[a-z0-9][a-z0-9.-]{1,63}\.json$/', $fileName ) ) {
			return Result::err( new Failure( 'dataset.invalid_name', $fileName ) );
		}

		$base = \rtrim( \trim( $this->baseUrl ), '/' );

		if ( '' === $base || '' === \trim( $licenceKey ) ) {
			// No channel or no key: the paid feed is not asked for at all, which is what a Free site wants.
			return Result::err( new Failure( 'dataset.no_source' ) );
		}

		$allowed = $this->guard->check( $base . '/' . self::LICENCED_PATH );

		if ( $allowed->isErr() ) {
			return Result::err( new Failure( 'dataset.url_rejected', $fileName ) );
		}

		$response = \wp_remote_post(
			$allowed->unwrap(),
			array(
				'timeout'             => \max( 1, $this->settings->get( SettingKey::RemoteTimeoutMs )->asInt() ) / 1000,
				'redirection'         => 0,
				'sslverify'           => true,
				// Base64 inflates the payload by a third and the envelope adds a signature.
				'limit_response_size' => self::MAX_BYTES * 2,
				'headers'             => array(
					'Accept'       => 'application/json',
					'Content-Type' => 'application/json',
				),
				'user-agent'          => $this->userAgent,
				// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- built inside the request array so the whole fetch path stays mockable in unit tests.
				'body'                => (string) \json_encode(
					array(
						'key'     => \trim( $licenceKey ),
						'dataset' => $fileName,
					)
				),
			)
		);

		if ( \is_wp_error( $response ) ) {
			return Result::err( new Failure( 'dataset.timeout', \substr( $response->get_error_code(), 0, 40 ) ) );
		}

		$status = (int) \wp_remote_retrieve_response_code( $response );

		if ( 200 !== $status ) {
			// 402 is the interesting one: the key is genuine but lapsed or refunded.
			return Result::err( new Failure( 'dataset.licence_refused', 'status ' . (string) $status ) );
		}

		return self::envelope( $fileName, \wp_remote_retrieve_body( $response ) );
	}

	/**
	 * Reads the licensed endpoint's JSON envelope, or explains why it is not one.
	 *
	 * @param string $fileName Dataset the answer should be about.
	 * @param string $body Raw response body.
	 * @return Result<array{payload:string,signature:string,sha256:string}>
	 */
	private static function envelope( string $fileName, string $body ): Result {
		$decoded = \json_decode( $body, true );

		if ( ! \is_array( $decoded ) || ( $decoded['dataset'] ?? null ) !== $fileName ) {
			return Result::err( new Failure( 'dataset.envelope_invalid', $fileName ) );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- the envelope carries a base64 payload by contract; the signature below is what decides whether it is trusted.
		$payload = \is_string( $decoded['payload'] ?? null ) ? \base64_decode( $decoded['payload'], true ) : false;
		$sig     = \is_string( $decoded['signature'] ?? null ) ? \trim( $decoded['signature'] ) : '';

		if ( false === $payload || '' === $payload || '' === $sig ) {
			return Result::err( new Failure( 'dataset.envelope_invalid', $fileName ) );
		}

		return Result::ok(
			array(
				'payload'   => $payload,
				'signature' => $sig,
				'sha256'    => \hash( 'sha256', $payload ),
			)
		);
	}

	/**
	 * One HTTP GET with a hard bound on time and size.
	 *
	 * @param string $fileName File to request.
	 * @param int    $maxBytes Largest body accepted.
	 * @return Result<string> Raw body, or an empty string on 304.
	 */
	private function get( string $fileName, int $maxBytes ): Result {
		// `.sig` is published next to a revocation list: a detached signature, not JSON, but the same
		// fetcher and the same size bound (ADR-074).
		if ( 1 !== \preg_match( '/^[a-z0-9][a-z0-9.-]{1,63}\.(?:json|sig)$/', $fileName ) ) {
			return Result::err( new Failure( 'dataset.invalid_name', $fileName ) );
		}

		$url = $this->url( $fileName );

		if ( null === $url ) {
			// No channel configured: a build without a base URL never touches the network.
			return Result::err( new Failure( 'dataset.no_source' ) );
		}

		$allowed = $this->guard->check( $url );

		if ( $allowed->isErr() ) {
			return Result::err( new Failure( 'dataset.url_rejected', $fileName ) );
		}

		$headers = array( 'Accept' => 'application/json' );
		$etag    = $this->etag( $fileName );

		if ( '' !== $etag ) {
			$headers['If-None-Match'] = $etag;
		}

		$response = \wp_remote_get(
			$allowed->unwrap(),
			array(
				// Stored in ms for the settings screen; the HTTP API wants seconds.
				'timeout'             => \max( 1, $this->settings->get( SettingKey::RemoteTimeoutMs )->asInt() ) / 1000,
				'redirection'         => 2,
				'sslverify'           => true,
				'limit_response_size' => $maxBytes,
				'headers'             => $headers,
				// The whole fingerprint the server sees: a plugin version, nothing site-specific.
				'user-agent'          => $this->userAgent,
			)
		);

		if ( \is_wp_error( $response ) ) {
			return Result::err( new Failure( 'dataset.timeout', \substr( $response->get_error_code(), 0, 40 ) ) );
		}

		$status = (int) \wp_remote_retrieve_response_code( $response );

		if ( 304 === $status ) {
			// Nothing changed since the last run: no body, and the caller keeps what it has.
			return Result::ok( '' );
		}

		if ( 200 !== $status ) {
			return Result::err( new Failure( 'dataset.http_error', 'status ' . (string) $status ) );
		}

		$body = \wp_remote_retrieve_body( $response );

		if ( '' === $body ) {
			return Result::err( new Failure( 'dataset.empty', $fileName ) );
		}

		if ( \strlen( $body ) > $maxBytes ) {
			return Result::err( new Failure( 'dataset.too_large', $fileName ) );
		}

		$this->rememberEtag( $fileName, $response );

		return Result::ok( $body );
	}

	/**
	 * Last `ETag` seen for a file.
	 *
	 * @param string $fileName File name.
	 * @return string
	 */
	private function etag( string $fileName ): string {
		$stored = \get_option( self::ETAG_OPTION, array() );

		if ( ! \is_array( $stored ) ) {
			return '';
		}

		$value = $stored[ $fileName ] ?? '';

		return \is_string( $value ) ? $value : '';
	}

	/**
	 * Remembers the `ETag` of a 200 answer, and only when it changed.
	 *
	 * @param string              $fileName File name.
	 * @param array<string,mixed> $response HTTP response.
	 * @return void
	 */
	private function rememberEtag( string $fileName, array $response ): void {
		$etag = \wp_remote_retrieve_header( $response, 'etag' );

		if ( ! \is_string( $etag ) || '' === $etag || $etag === $this->etag( $fileName ) ) {
			return;
		}

		$stored = \get_option( self::ETAG_OPTION, array() );
		$stored = \is_array( $stored ) ? $stored : array();

		$stored[ $fileName ] = $etag;

		\update_option( self::ETAG_OPTION, $stored, false );
	}

	/**
	 * Absolute URL of one file, or null when no channel is configured.
	 *
	 * @param string $fileName File name.
	 * @return string|null
	 */
	private function url( string $fileName ): ?string {
		$base = \rtrim( \trim( $this->baseUrl ), '/' );

		return '' === $base ? null : $base . '/' . $fileName;
	}
}
