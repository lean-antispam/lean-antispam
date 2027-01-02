<?php
/**
 * Tests for the reputation passthrough, decision log and suppression privacy (T2, T8.8, T14).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Action;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Decision;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Score;
use AntiSpam\Core\Domain\SettingKey;
use AntiSpam\Core\Domain\SettingValue;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Adapter\WpDecisionLog;
use AntiSpam\Platform\WordPress\Adapter\WpReputationProvider;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Tests\Support\FakeWpdb;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\InMemorySettingsRepository;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;
use WP_Error;

/**
 * Whatever leaves the site must be a hash; whatever comes back must be validated.
 */
final class ReputationAndLoggingTest extends WordPressTestCase {

	/**
	 * Installs a fake database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();
		Functions\when( 'add_query_arg' )->alias(
			static fn ( array $args, string $url ): string => $url . '?' . \http_build_query( $args )
		);
	}

	/**
	 * Without a key nothing is sent anywhere.
	 *
	 * @return void
	 */
	public function test_without_key_nothing_is_requested(): void {
		Functions\expect( 'wp_remote_get' )->never();

		$provider = new WpReputationProvider( new InMemorySettingsRepository(), new FrozenClock() );
		$result   = $provider->lookup( IpAddress::fromString( '203.0.113.7' ) );

		self::assertSame( 'reputation.no_key', $result->failure()?->code() );
		self::assertSame( 'abuseipdb:none', $provider->hashCode() );
	}

	/**
	 * Private and loopback addresses never trigger a lookup.
	 *
	 * @return void
	 */
	public function test_private_address_is_answered_locally(): void {
		Functions\expect( 'wp_remote_get' )->never();

		$result = $this->provider( 'abcdefghijklmnop' )->lookup( IpAddress::fromString( '127.0.0.1' ) );

		self::assertTrue( $result->isOk() );
		self::assertFalse( $result->unwrap()->isSpam() );
	}

	/**
	 * A 200 response becomes a normalised record.
	 *
	 * @return void
	 */
	public function test_successful_lookup_is_normalised(): void {
		$this->stubResponse(
			200,
			(string) \json_encode(
				array(
					'data' => array(
						'abuseConfidenceScore' => 87,
						'totalReports'         => 12,
					),
				)
			)
		);

		$result = $this->provider( 'abcdefghijklmnop' )->lookup( IpAddress::fromString( '203.0.113.7' ) );

		self::assertTrue( $result->isOk() );
		self::assertTrue( $result->unwrap()->isSpam() );
		self::assertSame( 87, $result->unwrap()->confidence() );
		self::assertSame( 'abuseipdb', $result->unwrap()->provider() );
	}

	/**
	 * HTTP errors and transport errors are distinct failures.
	 *
	 * @return void
	 */
	public function test_failures_are_reported_not_thrown(): void {
		$this->stubResponse( 500, '' );

		self::assertSame( 'reputation.http_error', $this->provider( 'abcdefghijklmnop' )->lookup( IpAddress::fromString( '203.0.113.7' ) )->failure()?->code() );

		Functions\when( 'wp_remote_get' )->justReturn( new WP_Error( 'http_request_failed', 'timeout' ) );
		Functions\when( 'is_wp_error' )->alias( static fn ( $value ): bool => $value instanceof WP_Error );

		self::assertSame( 'reputation.timeout', $this->provider( 'abcdefghijklmnop' )->lookup( IpAddress::fromString( '203.0.113.8' ) )->failure()?->code() );
	}

	/**
	 * A malformed body is rejected instead of trusted.
	 *
	 * @return void
	 */
	public function test_malformed_body_is_rejected(): void {
		$this->stubResponse( 200, 'not-json' );

		self::assertSame( 'reputation.bad_payload', $this->provider( 'abcdefghijklmnop' )->lookup( IpAddress::fromString( '203.0.113.9' ) )->failure()?->code() );
	}

	/**
	 * Decision rows store hashes and reason codes, never the address or the email.
	 *
	 * @return void
	 */
	public function test_decision_log_stores_hashes_only(): void {
		$clock = new FrozenClock();
		$log   = new WpDecisionLog( $clock, 'test-salt' );
		$score = Score::zero()->add( new Detection( DetectorKey::fromString( 'honeypot' ), 90, Reason::Honeypot ) );

		$log->record( Decision::of( Action::Block, $score ), 'comment', Subject::fromEmail( EmailAddress::fromString( 'bot@example.com' ) ) );

		$rows = $GLOBALS['wpdb']->inserted['wp_antispam_decisions'] ?? array();

		self::assertCount( 1, $rows );
		self::assertSame( 'block', $rows[0]['action'] );
		self::assertSame( 90, $rows[0]['score'] );
		self::assertSame( 'honeypot', $rows[0]['reasons'] );
		self::assertSame( 64, \strlen( (string) $rows[0]['subject_hash'] ) );
		self::assertStringNotContainsString( 'bot@example.com', (string) \json_encode( $rows[0] ) );
	}

	/**
	 * Summaries are parsed into action counters and purge reports a number.
	 *
	 * @return void
	 */
	public function test_summary_and_purge(): void {
		$log = new WpDecisionLog( new FrozenClock(), 'test-salt' );

		self::assertSame(
			array(
				'block'  => 3,
				'review' => 1,
			),
			$log->summary( 7 )
		);
		self::assertSame( 0, $log->purgeOlderThan( 30 ) );
	}

	/**
	 * Suppression queries carry the hash, never the raw address.
	 *
	 * @return void
	 */
	public function test_suppression_queries_are_hashed(): void {
		$clock   = new FrozenClock();
		$store   = new WpSuppressionStore( $clock, 'test-salt' );
		$email   = EmailAddress::fromString( 'vip@example.com' );
		$subject = Subject::fromEmail( $email );
		$context = new Context( 'site-hash', false, 'uk', 'req-1', $clock );

		$store->suppress( $subject, $context, Reason::Suppressed );
		$store->isSuppressed( $subject, $context );

		$sql = \implode( "\n", $GLOBALS['wpdb']->queries );

		self::assertStringContainsString( $subject->hash( 'test-salt' ), $sql );
		self::assertStringNotContainsString( 'vip@example.com', $sql );
	}

	/**
	 * A permanent suppression writes the SQL NULL keyword — binding null would store a zero date
	 * and make the row invisible to `expires_at IS NULL` (found on real MariaDB).
	 *
	 * @return void
	 */
	public function test_permanent_suppression_writes_sql_null(): void {
		$clock   = new FrozenClock();
		$store   = new WpSuppressionStore( $clock, 'test-salt' );
		$subject = Subject::fromEmail( EmailAddress::fromString( 'vip@example.com' ) );

		$store->suppress( $subject, new Context( 'site-hash', false, 'uk', 'req-1', $clock ), Reason::Suppressed );

		$sql = \implode( "\n", $GLOBALS['wpdb']->queries );

		self::assertStringContainsString( ', NULL)', $sql );
		self::assertStringNotContainsString( "''", $sql );
	}

	/**
	 * A temporary suppression binds a real timestamp instead of NULL.
	 *
	 * @return void
	 */
	public function test_temporary_suppression_binds_a_date(): void {
		$clock   = new FrozenClock();
		$store   = new WpSuppressionStore( $clock, 'test-salt', 2 );
		$subject = Subject::fromEmail( EmailAddress::fromString( 'temp@example.com' ) );

		$store->suppress( $subject, new Context( 'site-hash', false, 'uk', 'req-1', $clock ), Reason::Suppressed );

		$sql = \implode( "\n", $GLOBALS['wp_wpdb_queries'] ?? array() );

		self::assertStringNotContainsString( ', NULL)', \implode( "\n", $GLOBALS['wpdb']->queries ) );
		self::assertStringContainsString( '2026-01-03 00:00:00', \implode( "\n", $GLOBALS['wpdb']->queries ) );
		unset( $sql );
	}

	/**
	 * Provider with a configured key.
	 *
	 * @param string $key API key.
	 * @return WpReputationProvider
	 */
	private function provider( string $key ): WpReputationProvider {
		$settings = new InMemorySettingsRepository();
		$settings->set( SettingKey::ReputationApiKey, SettingValue::fromString( $key ) );

		return new WpReputationProvider( $settings, new FrozenClock() );
	}

	/**
	 * Stubs a remote response.
	 *
	 * @param int    $status HTTP status.
	 * @param string $body Response body.
	 * @return void
	 */
	private function stubResponse( int $status, string $body ): void {
		Functions\when( 'wp_remote_get' )->justReturn( array( 'response' => array( 'code' => $status ) ) );
		Functions\when( 'is_wp_error' )->justReturn( false );
		Functions\when( 'wp_remote_retrieve_response_code' )->justReturn( $status );
		Functions\when( 'wp_remote_retrieve_body' )->justReturn( $body );
	}
}
