<?php
/**
 * Standalone settings repository against the shared contract (docs/TESTING.md T5, S9).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Platform\Standalone\Adapter\StandaloneSettingsRepository;
use PHPUnit\Framework\Attributes\Group;

/**
 * The JSON-file adapter, exercised on a real temporary file so the round-trip is the real one.
 */
#[Group( 'standalone' )]
final class StandaloneSettingsRepositoryContractTest extends SettingsRepositoryContract {

	/**
	 * Settings file for the test.
	 *
	 * @var string
	 */
	private string $path = '';

	/**
	 * Creates a unique settings path.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->path = \sys_get_temp_dir() . '/antispam-settings-' . \bin2hex( \random_bytes( 8 ) ) . '.json';
	}

	/**
	 * Removes the files the adapter wrote.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		foreach ( array( $this->path, $this->path . '.tmp' ) as $file ) {
			if ( \is_file( $file ) ) {
				\unlink( $file );
			}
		}

		parent::tearDown();
	}

	/**
	 * Fresh repository over an empty file.
	 *
	 * @return SettingsRepositoryInterface
	 */
	protected function repository(): SettingsRepositoryInterface {
		return new StandaloneSettingsRepository( $this->path );
	}

	/**
	 * A second instance reads what the first one saved: settings outlive the request.
	 *
	 * @return void
	 */
	public function test_values_survive_a_new_instance(): void {
		$first = new StandaloneSettingsRepository( $this->path );
		$first->set( \AntiSpam\Core\Domain\SettingKey::ThresholdBlock, \AntiSpam\Core\Domain\SettingValue::fromInt( 91 ) );

		$second = new StandaloneSettingsRepository( $this->path );

		self::assertSame( 91, $second->get( \AntiSpam\Core\Domain\SettingKey::ThresholdBlock )->asInt() );
		self::assertSame( 1, $second->revision() );
	}
}
