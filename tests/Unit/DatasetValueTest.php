<?php
/**
 * Unit tests for dataset identifiers and reputation records (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\DatasetId;
use AntiSpam\Core\Domain\DatasetVersion;
use AntiSpam\Core\Domain\ReputationRecord;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * Dataset metadata is hash-pinned (ADR-001); reputation values are normalised to 0..100.
 */
final class DatasetValueTest extends TestCase {

	/**
	 * Dataset ids are validated slugs that compare by value.
	 *
	 * @return void
	 */
	public function test_dataset_id(): void {
		$id = DatasetId::fromString( 'disposable-domains' );

		self::assertSame( 'disposable-domains', $id->value() );
		self::assertSame( 'disposable-domains', (string) $id );
		self::assertTrue( $id->equals( DatasetId::fromString( 'disposable-domains' ) ) );
		self::assertFalse( $id->equals( DatasetId::fromString( 'tor-exit-nodes' ) ) );

		$threw = false;

		try {
			DatasetId::fromString( 'Not A Slug' );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * Dataset versions are opaque but validated.
	 *
	 * @return void
	 */
	public function test_dataset_version(): void {
		$version = DatasetVersion::fromString( '2026.12.09' );

		self::assertSame( '2026.12.09', $version->value() );
		self::assertSame( '2026.12.09', (string) $version );
		self::assertTrue( $version->equals( DatasetVersion::fromString( '2026.12.09' ) ) );
		self::assertFalse( $version->equals( DatasetVersion::fromString( '2026.12.10' ) ) );

		$threw = false;

		try {
			DatasetVersion::fromString( '' );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}

	/**
	 * Unknown reputation is neutral and carries evidence.
	 *
	 * @return void
	 */
	public function test_reputation_record(): void {
		$now   = new DateTimeImmutable( '2026-01-01T00:00:00+00:00' );
		$known = new ReputationRecord( true, 90, 'abuseipdb', $now, array( 'reports' => '17' ) );

		self::assertTrue( $known->isSpam() );
		self::assertSame( 90, $known->confidence() );
		self::assertSame( 'abuseipdb', $known->provider() );
		self::assertSame( $now, $known->observedAt() );
		self::assertSame( array( 'reports' => '17' ), $known->evidence() );

		$unknown = ReputationRecord::unknown( $now );

		self::assertFalse( $unknown->isSpam() );
		self::assertSame( 0, $unknown->confidence() );
		self::assertSame( 'none', $unknown->provider() );
		self::assertSame( array(), $unknown->evidence() );
	}

	/**
	 * Confidence outside 0..100 is rejected.
	 *
	 * @return void
	 */
	public function test_reputation_confidence_bounds(): void {
		$threw = false;

		try {
			new ReputationRecord( true, 101, 'provider', new DateTimeImmutable() );
		} catch ( InvalidArgumentException $exception ) {
			$threw = true;
		}

		self::assertTrue( $threw );
	}
}
