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
	 * Every case has its documented default: a match arm removed would throw, a wrong constant is red.
	 *
	 * @return void
	 */
	public function test_every_case_has_its_documented_default(): void {
		$expected = array(
			'fail_mode'            => 'fail_open',
			'threshold_block'      => 70,
			'threshold_review'     => 50,
			'threshold_challenge'  => 35,
			'remote_timeout_ms'    => 800,
			'reputation_ttl'       => 86400,
			'reputation_api_key'   => '',
			'retention_days'       => 30,
			'telemetry_enabled'    => false,
			'login_guard'          => true,
			'dataset_updates'      => false,
			'threshold_order_hold' => 60,
			'dry_run'              => false,
			'early_list_deny'      => true,
			'early_flood_mode'     => 'log',
			'early_flood_limit'    => 20,
			'early_flood_window'   => 60,
			'early_policy'         => '',
		);

		$seen = array();

		foreach ( SettingKey::cases() as $key ) {
			$default = $key->defaultValue();

			self::assertArrayHasKey( $key->value, $expected, 'no expectation for ' . $key->value );
			$want = $expected[ $key->value ];

			if ( \is_bool( $want ) ) {
				self::assertSame( $want, $default->asBool(), $key->value );
			} elseif ( \is_int( $want ) ) {
				self::assertSame( $want, $default->asInt(), $key->value );
			} else {
				self::assertSame( $want, $default->asString(), $key->value );
			}

			$seen[] = $key->value;
		}

		self::assertSame( \array_keys( $expected ), $seen, 'every documented key is a case' );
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
