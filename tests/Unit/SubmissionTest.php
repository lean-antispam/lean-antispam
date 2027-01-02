<?php
/**
 * Unit tests for Submission immutability and meta (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

/**
 * Adapters enrich a submission by copying, never by mutating.
 */
final class SubmissionTest extends TestCase {

	/**
	 * Accessors return what was passed in.
	 *
	 * @return void
	 */
	public function test_exposes_its_parts(): void {
		$submission = $this->submission();

		self::assertSame( SubmissionKind::Checkout, $submission->kind() );
		self::assertSame( '203.0.113.7', (string) $submission->ip() );
		self::assertSame( 'user@example.com', (string) $submission->email() );
		self::assertSame( 'order-1', $submission->id()->value() );
		self::assertSame( 'hello', $submission->content()->text() );
	}

	/**
	 * Meta defaults to null and is readable.
	 *
	 * @return void
	 */
	public function test_meta_lookup(): void {
		$submission = $this->submission();

		self::assertNull( $submission->meta( 'honeypot' ) );
		self::assertFalse( $submission->hasMeta( 'honeypot' ) );
	}

	/**
	 * Returns an enriched copy and leaves the original untouched.
	 *
	 * @return void
	 */
	public function test_with_meta_is_immutable(): void {
		$original = $this->submission();
		$enriched = $original->withMeta( 'honeypot', 'filled' );

		self::assertNull( $original->meta( 'honeypot' ) );
		self::assertSame( 'filled', $enriched->meta( 'honeypot' ) );
		self::assertTrue( $enriched->hasMeta( 'honeypot' ) );
		self::assertSame( $original->id(), $enriched->id() );
	}

	/**
	 * Missing IP/email are allowed (API calls may have neither).
	 *
	 * @return void
	 */
	public function test_allows_missing_ip_and_email(): void {
		$submission = new Submission(
			SubmissionId::fromString( 'api-1' ),
			SubmissionKind::Api,
			null,
			null,
			UserAgent::fromString( '' ),
			Content::empty(),
			array(),
			new DateTimeImmutable( '2026-01-01T00:00:00+00:00' )
		);

		self::assertNull( $submission->ip() );
		self::assertNull( $submission->email() );
		self::assertTrue( $submission->content()->isBlank() );
	}

	/**
	 * Builds a checkout submission.
	 *
	 * @return Submission
	 */
	private function submission(): Submission {
		return new Submission(
			SubmissionId::fromString( 'order-1' ),
			SubmissionKind::Checkout,
			IpAddress::fromString( '203.0.113.7' ),
			EmailAddress::fromString( 'user@example.com' ),
			UserAgent::fromString( 'Mozilla/5.0' ),
			Content::fromString( 'hello' ),
			array(),
			new DateTimeImmutable( '2026-01-01T00:00:00+00:00' )
		);
	}
}
