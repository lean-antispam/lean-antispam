<?php
/**
 * Site facts `status` reports: version, schema, dataset manifest (ADR-099).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

/**
 * Injected rather than read from constants inside the command, because `status` is the one command an
 * agency runs on a fleet and its output must be identical in tests and on a real box.
 */
interface SiteFactsInterface {

	/**
	 * Plugin version as shipped.
	 *
	 * @return string
	 */
	public function pluginVersion(): string;

	/**
	 * Schema version actually recorded in the database.
	 *
	 * @return int
	 */
	public function schemaVersion(): int;

	/**
	 * Files of the bundled dataset manifest: name => {sha256, bytes}.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function datasetFiles(): array;
}
