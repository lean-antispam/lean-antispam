<?php
/**
 * Schema migration for a host that has no schema.
 *
 * @package AntiSpam\Platform\Standalone
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\Standalone\Adapter;

use AntiSpam\Core\Contract\MigrationInterface;

/**
 * Settings live in a JSON file and buckets in the injected cache, so there is nothing to migrate.
 * The port still needs an explicit answer — silence would read as "nobody thought about it", and
 * a future file-backed store can replace this class without touching a single Core file.
 */
final class StandaloneMigration implements MigrationInterface {

	/**
	 * Current schema version: the first one, because there is no schema.
	 *
	 * @return int
	 */
	public function version(): int {
		return 1;
	}

	/**
	 * Nothing to create.
	 *
	 * @return void
	 */
	public function up(): void {
	}

	/**
	 * Nothing to drop.
	 *
	 * @return void
	 */
	public function down(): void {
	}
}
