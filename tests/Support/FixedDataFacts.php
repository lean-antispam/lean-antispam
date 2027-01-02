<?php
/**
 * Test double: what is stored on an empty site (docs/WP-UI-PLAN.md U5).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Platform\WordPress\Admin\DataFactsInterface;

/**
 * Fixed counts and dataset lists: the Data tab is markup over this array, so the array is the test.
 */
final class FixedDataFacts implements DataFactsInterface {

	/**
	 * Builds the double.
	 *
	 * @param array{rows:int,suppressions:int,candidates:int,lists:int|null,datasets:list<string>,rollbacks:list<string>,next_purge:int} $facts Facts to report.
	 */
	public function __construct(
		private readonly array $facts = array(
			'rows'         => 0,
			'suppressions' => 0,
			'candidates'   => 0,
			'lists'        => null,
			'datasets'     => array(),
			'rollbacks'    => array(),
			'next_purge'   => 0,
		)
	) {
	}

	/**
	 * {@inheritDoc}
	 */
	public function facts(): array {
		return $this->facts;
	}
}
