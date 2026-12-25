<?php
/**
 * Test double: migration that records the calls it receives.
 *
 * @package AntiSpam\Tests\Support
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Core\Contract\MigrationInterface;

/**
 * Lets migration tests assert ordering and idempotency without touching a database.
 */
final class RecordingMigration implements MigrationInterface {

	/**
	 * Recorded calls, e.g. "up:1".
	 *
	 * @var list<string>
	 */
	public array $calls = array();

	/**
	 * Builds the migration.
	 *
	 * @param int $version Version.
	 */
	public function __construct( private readonly int $version ) {
	}

	/**
	 * Target version.
	 *
	 * @return int
	 */
	public function version(): int {
		return $this->version;
	}

	/**
	 * Records the up() call.
	 *
	 * @return void
	 */
	public function up(): void {
		$this->calls[] = 'up:' . $this->version;
	}

	/**
	 * Records the down() call.
	 *
	 * @return void
	 */
	public function down(): void {
		$this->calls[] = 'down:' . $this->version;
	}
}
