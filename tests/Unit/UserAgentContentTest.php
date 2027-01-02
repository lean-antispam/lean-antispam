<?php
/**
 * Unit tests for UserAgent and Content bounds (docs/TESTING.md T2, T9.16).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\UserAgent;
use PHPUnit\Framework\TestCase;

/**
 * Hostile headers and bodies must be bounded, never fatal.
 */
final class UserAgentContentTest extends TestCase {

	/**
	 * An absent header becomes an empty agent.
	 *
	 * @return void
	 */
	public function test_absent_user_agent_is_empty(): void {
		self::assertTrue( UserAgent::fromString( null )->isEmpty() );
		self::assertFalse( UserAgent::fromString( 'Mozilla/5.0' )->isEmpty() );
	}

	/**
	 * Long headers are capped at 512 bytes.
	 *
	 * @return void
	 */
	public function test_user_agent_is_capped(): void {
		$agent = UserAgent::fromString( \str_repeat( 'a', 5000 ) );

		self::assertSame( 512, \strlen( $agent->value() ) );
	}

	/**
	 * Scripted clients are recognised.
	 *
	 * @return void
	 */
	public function test_detects_bot_like_agents(): void {
		self::assertTrue( UserAgent::fromString( 'curl/8.4.0' )->isBotLike() );
		self::assertTrue( UserAgent::fromString( 'python-requests/2.31' )->isBotLike() );
		self::assertFalse( UserAgent::fromString( 'Mozilla/5.0 (X11; Linux x86_64) Firefox/127.0' )->isBotLike() );
	}

	/**
	 * Fingerprints are stable and short.
	 *
	 * @return void
	 */
	public function test_fingerprint_is_stable(): void {
		$agent = UserAgent::fromString( 'Mozilla/5.0' );

		self::assertSame( $agent->fingerprint(), $agent->fingerprint() );
		self::assertSame( 16, \strlen( $agent->fingerprint() ) );
	}

	/**
	 * Content is truncated to the byte budget.
	 *
	 * @return void
	 */
	public function test_content_is_truncated(): void {
		$content = Content::fromString( \str_repeat( 'a', 100 ), 10 );

		self::assertSame( 10, $content->length() );
	}

	/**
	 * Truncation never leaves a broken UTF-8 sequence (no mbstring required).
	 *
	 * @return void
	 */
	public function test_truncation_keeps_valid_utf8(): void {
		$content = Content::fromString( 'привіт', 5 );

		self::assertSame( 1, \preg_match( '//u', $content->text() ) );
		self::assertTrue( $content->length() <= 5 );
	}

	/**
	 * Blank and link detection.
	 *
	 * @return void
	 */
	public function test_blank_and_link_helpers(): void {
		self::assertTrue( Content::empty()->isBlank() );
		self::assertTrue( Content::fromString( "  \n\t " )->isBlank() );
		self::assertFalse( Content::fromString( 'hello' )->isBlank() );
		self::assertSame( 2, Content::fromString( 'see https://a.example and http://b.example' )->linkCount() );
	}
}
