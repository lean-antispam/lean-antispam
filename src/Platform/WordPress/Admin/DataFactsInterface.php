<?php
/**
 * What the "Data" tab may read about this site (docs/WP-UI-PLAN.md U5, U3.4).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Admin;

/**
 * A narrow read port, so the screen that lists what is stored can be asserted without a database.
 *
 * Counting is a read: nothing here writes, deletes or schedules anything.
 */
interface DataFactsInterface {

	/**
	 * How much of what this plugin stores exists on this site right now.
	 *
	 * @return array{rows:int,suppressions:int,candidates:int,lists:int|null,datasets:list<string>,rollbacks:list<string>,next_purge:int}
	 */
	public function facts(): array;
}
