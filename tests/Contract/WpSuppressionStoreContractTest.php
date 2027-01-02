<?php
/**
 * WordPress suppression store against the shared contract (docs/TESTING.md T5, T14).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Platform\WordPress\Adapter\WpSuppressionStore;
use AntiSpam\Tests\Support\FakeWpdb;

/**
 * Table-backed store, exercised against a fake `$wpdb` that understands its statements.
 */
final class WpSuppressionStoreContractTest extends SuppressionStoreContract {

	/**
	 * Installs a fresh fake database.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();
	}

	/**
	 * Fresh store over the fake database.
	 *
	 * @param int $ttlDays Lifetime in days, 0 for permanent.
	 * @return SuppressionStoreInterface
	 */
	protected function store( int $ttlDays = 0 ): SuppressionStoreInterface {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();

		return new WpSuppressionStore( $this->clock(), 'test-salt', $ttlDays );
	}
}
