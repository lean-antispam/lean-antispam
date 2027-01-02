<?php
/**
 * Test double: fixed site facts (ADR-099).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use AntiSpam\Platform\WordPress\Cli\SiteFactsInterface;

/**
 * `status` is compared row by row in tests, so the facts it reports come from here instead of from
 * constants and a manifest file.
 */
final class FixedSiteFacts implements SiteFactsInterface {

	/**
	 * Builds the double.
	 *
	 * @param string                            $version Plugin version.
	 * @param int                               $schema Schema version.
	 * @param array<string,array<string,mixed>> $files Dataset manifest.
	 */
	public function __construct(
		private readonly string $version = '1.2.0',
		private readonly int $schema = 5,
		private readonly array $files = array(
			'disposable-domains.bloom' => array( 'bytes' => 69151 ),
		)
	) {
	}

	/**
	 * Plugin version.
	 *
	 * @return string
	 */
	public function pluginVersion(): string {
		return $this->version;
	}

	/**
	 * Schema version.
	 *
	 * @return int
	 */
	public function schemaVersion(): int {
		return $this->schema;
	}

	/**
	 * Dataset manifest.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function datasetFiles(): array {
		return $this->files;
	}
}
