<?php
/**
 * Port: schema/data migration step (docs/PLAN.md S4).
 *
 * @package AntiSpam\Core\Contract
 */

declare( strict_types = 1 );

namespace AntiSpam\Core\Contract;

/**
 * Every migration must be reversible: the release gate tests a downgrade (T15.5).
 */
interface MigrationInterface {

	/**
	 * Target schema version, strictly increasing.
	 *
	 * @return int
	 */
	public function version(): int;

	/**
	 * Applies the migration; must be idempotent when re-run.
	 *
	 * @return void
	 */
	public function up(): void;

	/**
	 * Reverts the migration.
	 *
	 * @return void
	 */
	public function down(): void;
}
