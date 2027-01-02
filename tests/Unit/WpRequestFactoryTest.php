<?php
/**
 * Tests for the WordPress request mapper (docs/TESTING.md T2, T8.9, T8.10).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use AntiSpam\Tests\Support\FrozenClock;
use AntiSpam\Tests\Support\WordPressTestCase;
use Brain\Monkey\Functions;

/**
 * The one place that reads superglobals must treat every header as hostile.
 */
final class WpRequestFactoryTest extends WordPressTestCase {

	/**
	 * Resets superglobals between tests.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$_SERVER = array();
		$_POST   = array();
	}

	/**
	 * A direct client address is used when no proxy is trusted.
	 *
	 * @return void
	 */
	public function test_client_ip_without_trusted_proxy(): void {
		$_SERVER['REMOTE_ADDR']          = '203.0.113.9';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';

		$factory = new WpRequestFactory( new FrozenClock() );

		self::assertSame( '203.0.113.9', (string) $factory->clientIp() );
	}

	/**
	 * A forwarding header is honoured only for a trusted proxy (T8.9).
	 *
	 * @return void
	 */
	public function test_client_ip_with_trusted_proxy(): void {
		$_SERVER['REMOTE_ADDR']          = '10.0.0.5';
		$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.77, 10.0.0.5';

		$factory = new WpRequestFactory( new FrozenClock(), array( '10.0.0.5' ) );

		self::assertSame( '198.51.100.77', (string) $factory->clientIp() );

		$untrusted = new WpRequestFactory( new FrozenClock(), array( '10.9.9.9' ) );

		self::assertSame( '10.0.0.5', (string) $untrusted->clientIp() );
	}

	/**
	 * Garbage addresses are rejected instead of trusted.
	 *
	 * @return void
	 */
	public function test_invalid_remote_addr_is_ignored(): void {
		$_SERVER['REMOTE_ADDR'] = 'not-an-ip';

		self::assertNull( ( new WpRequestFactory( new FrozenClock() ) )->clientIp() );
	}

	/**
	 * Posted fields are sanitised and only requested names are read.
	 *
	 * @return void
	 */
	public function test_posted_fields_are_whitelisted(): void {
		$_POST = array(
			'antispam_hp'   => "  bot\nvalue  ",
			'antispam_ts'   => '1767225600',
			'unrelated_key' => 'should-not-be-read',
		);

		$fields = ( new WpRequestFactory( new FrozenClock() ) )->postedFields( WpRequestFactory::trapFields() );

		self::assertSame( array( 'antispam_hp', 'antispam_ts' ), \array_keys( $fields ) );
		self::assertArrayNotHasKey( 'unrelated_key', $fields );
	}

	/**
	 * Submission meta carries the traps and a computed form age; content and email are typed.
	 *
	 * @return void
	 */
	public function test_from_fields_builds_a_typed_submission(): void {
		$clock   = new FrozenClock( '2026-01-01T00:10:00+00:00' );
		$factory = new WpRequestFactory( $clock );
		$fields  = array(
			'comment'     => 'hello there',
			'email'       => 'user@example.com',
			'antispam_hp' => 'filled',
			'antispam_ts' => '1767225600',
		);

		$submission = $factory->fromFields( SubmissionKind::Comment, $fields );

		self::assertSame( 'hello there', $submission->content()->text() );
		self::assertSame( 'user@example.com', (string) $submission->email() );
		self::assertSame( 'filled', $submission->meta( 'antispam_hp' ) );
		self::assertSame( '600', $submission->meta( 'form_age_seconds' ) );
	}

	/**
	 * Invalid email and absent timestamp degrade to null/absent instead of throwing.
	 *
	 * @return void
	 */
	public function test_from_fields_tolerates_missing_values(): void {
		$submission = ( new WpRequestFactory( new FrozenClock() ) )->fromFields( SubmissionKind::ContactForm, array( 'email' => 'nope' ) );

		self::assertNull( $submission->email() );
		self::assertNull( $submission->meta( 'form_age_seconds' ) );
		self::assertSame( '', $submission->content()->text() );
	}

	/**
	 * Context is trust-aware and uses a hashed site id, never a URL.
	 *
	 * @return void
	 */
	public function test_context_is_opaque_and_locale_normalised(): void {
		$factory = new WpRequestFactory( new FrozenClock() );

		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'current_user_can' )->justReturn( true );
		Functions\when( 'determine_locale' )->justReturn( 'uk' );

		$context = $factory->context();

		self::assertTrue( $context->canModerate() );
		self::assertSame( 'uk', $context->locale() );
		self::assertSame( 16, \strlen( $context->siteId() ) );
		self::assertStringNotContainsString( 'example.test', $context->siteId() );
	}

	/**
	 * A comment moderator is trusted too: an editor must not be blocked on their own site (ADR-097).
	 *
	 * @return void
	 */
	public function test_context_trusts_a_comment_moderator(): void {
		$factory = new WpRequestFactory( new FrozenClock() );

		Functions\when( 'is_user_logged_in' )->justReturn( true );
		Functions\when( 'determine_locale' )->justReturn( 'en_US' );
		Functions\when( 'current_user_can' )->alias(
			static fn( string $capability ): bool => 'moderate_comments' === $capability
		);

		self::assertTrue( $factory->context()->canModerate() );
	}

	/**
	 * A logged-out visitor is never trusted, whatever the capabilities would say.
	 *
	 * @return void
	 */
	public function test_context_does_not_trust_an_anonymous_visitor(): void {
		$factory = new WpRequestFactory( new FrozenClock() );

		Functions\when( 'is_user_logged_in' )->justReturn( false );
		Functions\when( 'determine_locale' )->justReturn( 'en_US' );
		Functions\when( 'current_user_can' )->justReturn( true );

		self::assertFalse( $factory->context()->canModerate() );
	}
}
