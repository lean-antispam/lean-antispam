<?php
/**
 * GDPR personal-data exporter (docs/TESTING.md T14).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table names; every value is bound via $wpdb->prepare().

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\PrivacyExporterInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;

/**
 * Because only hashes are stored, the honest answer is usually "nothing": that emptiness is a
 * factual result and the export reports the hash count so the data subject can see we hold a row.
 */
final class WpPrivacyExporter implements PrivacyExporterInterface {

	/**
	 * Builds the exporter.
	 *
	 * @param string $salt Per-site salt used for hashing.
	 */
	public function __construct( private readonly string $salt ) {
	}

	/**
	 * Personal data held for an address.
	 *
	 * @param string $email Address to look up.
	 * @return array<string,mixed> Export groups in the WordPress privacy format.
	 */
	public function export( string $email ): array {
		if ( ! EmailAddress::isValid( $email ) ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		$hash = Subject::fromEmail( EmailAddress::fromString( $email ) )->hash( $this->salt );
		$rows = $this->countRows( $hash );

		if ( 0 === $rows ) {
			return array(
				'data' => array(),
				'done' => true,
			);
		}

		return array(
			'data' => array(
				array(
					'group_id'    => 'antispam-decisions',
					'group_label' => \__( 'Anti-spam decisions', 'lean-antispam' ),
					'item_id'     => 'antispam-' . \substr( $hash, 0, 8 ),
					'data'        => array(
						array(
							'name'  => \__( 'Hashed identifier', 'lean-antispam' ),
							'value' => $hash,
						),
						array(
							'name'  => \__( 'Stored records', 'lean-antispam' ),
							'value' => (string) $rows,
						),
					),
				),
			),
			'done' => true,
		);
	}

	/**
	 * Counts decision rows for a subject hash.
	 *
	 * @param string $hash Subject hash.
	 * @return int
	 */
	private function countRows( string $hash ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table = MigrationRunner::table( 'decisions' );
		$query = $wpdb->prepare( 'SELECT COUNT(1) FROM ' . $table . ' WHERE subject_hash = %s', $hash );

		if ( ! \is_string( $query ) ) {
			return 0;
		}

		$count = $wpdb->get_var( $query );

		return \is_numeric( $count ) ? (int) $count : 0;
	}
}
