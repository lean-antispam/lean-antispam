<?php
/**
 * WordPress rate limiter against the shared contract (docs/TESTING.md T5, T9.11).
 *
 * @package AntiSpam\Tests\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Contract;

use AntiSpam\Core\Contract\RateLimiterInterface;
use AntiSpam\Platform\WordPress\Adapter\WpRateLimiter;
use AntiSpam\Tests\Support\FakeWpdb;

/**
 * Atomic counter in the options table: `option_value = option_value + 1` plus `LAST_INSERT_ID()`.
 */
final class WpRateLimiterContractTest extends RateLimiterContract {

	/**
	 * Fresh limiter over the shared frozen clock and an empty counter table.
	 *
	 * @return RateLimiterInterface
	 */
	protected function limiter(): RateLimiterInterface {
		$this->transients()->reset();
		$this->options()->reset();
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- tests replace the global database with a fake.
		$GLOBALS['wpdb'] = new FakeWpdb();

		return new WpRateLimiter( $this->clock() );
	}
}
