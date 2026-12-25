<?php
/**
 * Reputation provider that only calls out when the site owner supplied an API key.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\ReputationProviderInterface;
use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\ReputationRecord;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Support\Result;
use Psr\Clock\ClockInterface;

/**
 * User-key passthrough (ADR-004): we never ship a key, never proxy traffic, and stay silent
 * when no key is configured — the local engine keeps working either way.
 */
final class WpReputationProvider implements ReputationProviderInterface {

	/**
	 * Endpoint used for the lookup (AbuseIPDB-compatible contract).
	 */
	public const ENDPOINT = 'https://api.abuseipdb.com/api/v2/check';

	/**
	 * Builds the provider.
	 *
	 * @param SettingsRepositoryInterface $settings Settings port holding the optional key.
	 * @param ClockInterface              $clock Injected clock.
	 */
	public function __construct(
		private readonly SettingsRepositoryInterface $settings,
		private readonly ClockInterface $clock
	) {
	}

	/**
	 * Identity includes a key fingerprint so a changed key never reuses old cache entries.
	 *
	 * @return string
	 */
	public function hashCode(): string {
		$key = $this->apiKey();

		return 'abuseipdb:' . ( '' === $key ? 'none' : \substr( \hash( 'sha256', $key ), 0, 8 ) );
	}

	/**
	 * Looks the address up.
	 *
	 * @param IpAddress         $ip Client address.
	 * @param EmailAddress|null $email Submitted address.
	 * @return Result<\AntiSpam\Core\Domain\ReputationRecord> Successful value is a record; failures carry a Failure.
	 */
	public function lookup( IpAddress $ip, ?EmailAddress $email = null ): Result {
		unset( $email );

		$key = $this->apiKey();

		if ( '' === $key ) {
			return Result::err( new Failure( 'reputation.no_key' ) );
		}

		if ( $ip->isPrivate() || $ip->isLoopback() ) {
			return Result::ok( ReputationRecord::unknown( $this->clock->now() ) );
		}

		$timeout = \max( 100, $this->settings->get( SettingKey::RemoteTimeoutMs )->asInt() ) / 1000;

		$response = \wp_remote_get(
			\add_query_arg(
				array(
					'ipAddress'    => (string) $ip,
					'maxAgeInDays' => '90',
				),
				self::ENDPOINT
			),
			array(
				'timeout' => $timeout,
				'headers' => array(
					'Key'    => $key,
					'Accept' => 'application/json',
				),
			)
		);

		if ( \is_wp_error( $response ) ) {
			return Result::err( new Failure( 'reputation.timeout', \substr( $response->get_error_code(), 0, 40 ) ) );
		}

		$status = \wp_remote_retrieve_response_code( $response );

		if ( 200 !== $status ) {
			return Result::err( new Failure( 'reputation.http_error', 'status ' . (string) $status ) );
		}

		$body = \json_decode( \wp_remote_retrieve_body( $response ), true );

		if ( ! \is_array( $body ) || ! isset( $body['data'] ) || ! \is_array( $body['data'] ) ) {
			return Result::err( new Failure( 'reputation.bad_payload' ) );
		}

		$score   = isset( $body['data']['abuseConfidenceScore'] ) && \is_numeric( $body['data']['abuseConfidenceScore'] ) ? (int) $body['data']['abuseConfidenceScore'] : 0;
		$reports = isset( $body['data']['totalReports'] ) && \is_numeric( $body['data']['totalReports'] ) ? (int) $body['data']['totalReports'] : 0;

		return Result::ok(
			new ReputationRecord(
				$score >= 50,
				\max( 0, \min( 100, $score ) ),
				'abuseipdb',
				$this->clock->now(),
				array( 'reports' => (string) $reports )
			)
		);
	}

	/**
	 * Configured API key, or an empty string.
	 *
	 * @return string
	 */
	private function apiKey(): string {
		$key = $this->settings->get( SettingKey::ReputationApiKey )->asString();

		return 1 === \preg_match( '/^[A-Za-z0-9]{16,128}$/', $key ) ? $key : '';
	}
}
