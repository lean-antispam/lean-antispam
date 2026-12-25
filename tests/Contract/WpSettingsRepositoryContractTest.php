<?php
/**
 * WordPress settings repository against the shared contract (docs/TESTING.md T5).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\SettingsRepositoryInterface;
use AntiSpam\Platform\WordPress\Adapter\WpSettingsRepository;

/**
 * WordPress adapter, exercised through Brain Monkey option stubs.
 */
final class WpSettingsRepositoryContractTest extends SettingsRepositoryContract {

	/**
	 * Fresh adapter over an empty option store.
	 *
	 * @return SettingsRepositoryInterface
	 */
	protected function repository(): SettingsRepositoryInterface {
		$this->options()->reset();

		return new WpSettingsRepository();
	}
}
