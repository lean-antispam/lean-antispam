<?php
/**
 * Unit tests for SettingKey defaults (docs/TESTING.md T2).
 *
 * @package AntiSpam\Tests\Unit
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Unit;

use AntiSpam\Core\Domain\SettingKey;
use PHPUnit\Framework\TestCase;

/**
 * Defaults must be safe: fail-open and thresholds in a sane order.
 */
final class SettingKeyTest extends TestCase {

	/**
	 * Every key has a default and the production defaults are safe.
	 *
	 * @return void
	 */
	public function test_defaults_are_safe(): void {
		self::assertSame( 'fail_open', SettingKey::FailMode->defaultValue()->asString() );
		self::assertSame( 70, SettingKey::ThresholdBlock->defaultValue()->asInt() );
		self::assertSame( 50, SettingKey::ThresholdReview->defaultValue()->asInt() );
		self::assertSame( 35, SettingKey::ThresholdChallenge->defaultValue()->asInt() );
		self::assertSame( 800, SettingKey::RemoteTimeoutMs->defaultValue()->asInt() );
		self::assertSame( 86400, SettingKey::ReputationTtl->defaultValue()->asInt() );
	}

	/**
	 * Keys expose stable slugs for persistence.
	 *
	 * @return void
	 */
	public function test_keys_have_stable_slugs(): void {
		self::assertSame( 'threshold_block', SettingKey::ThresholdBlock->value );
		self::assertSame( 'reputation_ttl', SettingKey::ReputationTtl->value );
	}
}
