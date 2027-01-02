<?php
/**
 * Unit tests for the validation branches of the domain value objects (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Detection;
use AntiSpam\Core\Domain\DetectorKey;
use AntiSpam\Core\Domain\Failure;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Hostile or malformed input must be rejected, never silently accepted.
 */
final class DomainValidationTest extends TestCase {

	/**
	 * Detector keys accept slugs and reject anything else.
	 *
	 * @return void
	 */
	public function test_detector_key_slug_rules(): void {
		$key = DetectorKey::fromString( 'honeypot.field' );

		self::assertSame( 'honeypot.field', $key->value() );
		self::assertSame( 'honeypot.field', (string) $key );
		self::assertTrue( $key->equals( DetectorKey::fromString( 'honeypot.field' ) ) );
		self::assertFalse( $key->equals( DetectorKey::fromString( 'time.trap' ) ) );
		self::assertTrue( DetectorKey::isValid( 'rate_limit' ) );
		self::assertFalse( DetectorKey::isValid( 'Has Spaces' ) );

		$threw = false;

		try {
			DetectorKey::fromString( 'UPPER' );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * Submission ids accept safe identifiers and reject the rest.
	 *
	 * @return void
	 */
	public function test_submission_id_rules(): void {
		$id = SubmissionId::fromString( 'req:42' );

		self::assertSame( 'req:42', $id->value() );
		self::assertSame( 'req:42', (string) $id );
		self::assertTrue( $id->equals( SubmissionId::fromString( 'req:42' ) ) );
		self::assertFalse( $id->equals( SubmissionId::fromString( 'req:43' ) ) );

		$threw = false;

		try {
			SubmissionId::fromString( "bad\nid" );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * Failures compare by code and detail, and print readably.
	 *
	 * @return void
	 */
	public function test_failure_equality_and_string_form(): void {
		$failure = new Failure( 'dataset.corrupt', 'sha256 mismatch' );

		self::assertTrue( $failure->equals( new Failure( 'dataset.corrupt', 'sha256 mismatch' ) ) );
		self::assertFalse( $failure->equals( new Failure( 'dataset.corrupt' ) ) );
		self::assertSame( 'dataset.corrupt: sha256 mismatch', (string) $failure );
		self::assertSame( 'sha256 mismatch', $failure->detail() );
		self::assertSame( 'dataset.corrupt', ( new Failure( 'dataset.corrupt' ) )->code() );
	}

	/**
	 * Detections clamp weight, expose evidence and can be empty.
	 *
	 * @return void
	 */
	public function test_detection_rules(): void {
		$key       = DetectorKey::fromString( 'honeypot' );
		$detection = new Detection( $key, 40, Reason::Honeypot, array( 'field' => 'website' ) );

		self::assertSame( $key, $detection->key() );
		self::assertSame( 40, $detection->weight() );
		self::assertSame( Reason::Honeypot, $detection->reason() );
		self::assertSame( array( 'field' => 'website' ), $detection->evidence() );
		self::assertTrue( $detection->isSignal() );
		self::assertFalse( Detection::none( $key )->isSignal() );

		$threw = false;

		try {
			new Detection( $key, 101, Reason::Honeypot );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * User agents compare by value and the empty one prints as an empty string.
	 *
	 * @return void
	 */
	public function test_user_agent_equality(): void {
		$agent = UserAgent::fromString( 'Mozilla/5.0' );

		self::assertTrue( $agent->equals( UserAgent::fromString( 'Mozilla/5.0' ) ) );
		self::assertFalse( $agent->equals( UserAgent::fromString( 'curl/8' ) ) );
		self::assertSame( 'Mozilla/5.0', (string) $agent );
		self::assertSame( '', (string) UserAgent::fromString( null ) );
	}

	/**
	 * Content exposes its text and counts links only for http(s).
	 *
	 * @return void
	 */
	public function test_content_text_and_links(): void {
		$content = Content::fromString( 'buy now http://a.example or https://b.example' );

		self::assertSame( 'buy now http://a.example or https://b.example', $content->text() );
		self::assertSame( 'buy now http://a.example or https://b.example', (string) $content );
		self::assertSame( 2, $content->linkCount() );
		self::assertSame( 0, Content::empty()->linkCount() );
	}

	/**
	 * Challenge is meaningless for API submissions.
	 *
	 * @return void
	 */
	public function test_only_non_api_kinds_allow_challenge(): void {
		self::assertTrue( SubmissionKind::Comment->allowsChallenge() );
		self::assertTrue( SubmissionKind::Checkout->allowsChallenge() );
		self::assertFalse( SubmissionKind::Api->allowsChallenge() );
	}
}
