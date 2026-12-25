<?php
/**
 * Site facts for `wp antispam status` (ADR-099).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Cli;

use AntiSpam\Platform\WordPress\Migration\MigrationRunner;

/**
 * Reads three facts and nothing else: the shipped version, the schema version recorded in the
 * database (not the one the code would like), and the manifest that says which datasets are present.
 */
final class WpSiteFacts implements SiteFactsInterface {

	/**
	 * Plugin version.
	 *
	 * @return string
	 */
	public function pluginVersion(): string {
		return \defined( 'ANTISPAM_VERSION' ) ? \constant( 'ANTISPAM_VERSION' ) : '';
	}

	/**
	 * Schema version from the option WordPress actually stores.
	 *
	 * @return int
	 */
	public function schemaVersion(): int {
		$stored = \function_exists( 'get_option' ) ? \get_option( MigrationRunner::VERSION_OPTION, 0 ) : 0;

		return \is_numeric( $stored ) ? (int) $stored : 0;
	}

	/**
	 * The bundled manifest: dataset file => {sha256, bytes}.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public function datasetFiles(): array {
		$path = $this->datasetsDir() . '/manifest.json';

		if ( ! \is_readable( $path ) ) {
			return array();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local manifest next to the plugin, not a remote URL.
		$raw     = \file_get_contents( $path );
		$decoded = \is_string( $raw ) ? \json_decode( $raw, true ) : null;

		if ( ! \is_array( $decoded ) || ! isset( $decoded['datasets'] ) || ! \is_array( $decoded['datasets'] ) ) {
			return array();
		}

		$files = array();

		foreach ( $decoded['datasets'] as $name => $meta ) {
			if ( \is_string( $name ) && \is_array( $meta ) ) {
				$files[ $name ] = $meta;
			}
		}

		return $files;
	}

	/**
	 * Datasets directory, resolved the same way the rest of the adapter resolves it.
	 *
	 * @return string
	 */
	private function datasetsDir(): string {
		$dir = \defined( 'ANTISPAM_DIR' ) ? \constant( 'ANTISPAM_DIR' ) : \dirname( __DIR__, 4 );

		return $dir . '/datasets';
	}
}
