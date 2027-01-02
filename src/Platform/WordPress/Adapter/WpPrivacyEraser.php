<?php
/**
 * GDPR personal-data eraser (docs/TESTING.md T14).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table names; every value is bound via $wpdb->prepare().

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\PrivacyEraserInterface;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;

/**
 * Erasure deletes every row keyed by the address hash — decisions and suppressions alike.
 */
final class WpPrivacyEraser implements PrivacyEraserInterface {

	/**
	 * Builds the eraser.
	 *
	 * @param string $salt Per-site salt used for hashing.
	 */
	public function __construct( private readonly string $salt ) {
	}

	/**
	 * Deletes everything held for an address.
	 *
	 * @param string $email Address to erase.
	 * @return int Number of removed records.
	 */
	public function erase( string $email ): int {
		if ( ! EmailAddress::isValid( $email ) ) {
			return 0;
		}

		$hash    = Subject::fromEmail( EmailAddress::fromString( $email ) )->hash( $this->salt );
		$deleted = 0;

		foreach ( array( 'decisions', 'suppressions' ) as $suffix ) {
			$deleted += $this->deleteFrom( $suffix, $hash );
		}

		// Scan candidates hold no address, only the identifiers of the rows that were scanned — but a
		// row that names an erased comment is still personal data about it, so it goes too (P7.3).
		foreach ( $this->objectsOf( $email ) as $kind => $ids ) {
			$deleted += $this->deleteObjects( $kind, $ids );
		}

		return $deleted;
	}

	/**
	 * Platform identifiers this address owns: its comments and, if any, its user account.
	 *
	 * @param string $email Address.
	 * @return array<string,list<int>> Kind => identifiers.
	 */
	private function objectsOf( string $email ): array {
		$found = array(
			'comment' => array(),
			'user'    => array(),
		);

		if ( \function_exists( 'get_comments' ) ) {
			$ids = \get_comments(
				array(
					'author_email'  => $email,
					'status'        => 'all',
					'fields'        => 'ids',
					'number'        => 500,
					'no_found_rows' => true,
				)
			);

			foreach ( (array) $ids as $id ) {
				if ( \is_int( $id ) && $id > 0 ) {
					$found['comment'][] = $id;
				}
			}
		}

		if ( \function_exists( 'get_user_by' ) ) {
			$user = \get_user_by( 'email', $email );

			if ( $user instanceof \WP_User && $user->ID > 0 ) {
				$found['user'][] = $user->ID;
			}
		}

		return $found;
	}

	/**
	 * Deletes scan candidates pointing at erased rows.
	 *
	 * @param string    $kind History kind.
	 * @param list<int> $ids Identifiers.
	 * @return int
	 */
	private function deleteObjects( string $kind, array $ids ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table   = MigrationRunner::table( 'scan_candidates' );
		$deleted = 0;

		foreach ( $ids as $id ) {
			$query = $wpdb->prepare( 'DELETE FROM ' . $table . ' WHERE kind = %s AND object_id = %d', $kind, $id );

			if ( ! \is_string( $query ) ) {
				continue;
			}

			$count = $wpdb->query( $query );

			if ( \is_int( $count ) ) {
				$deleted += $count;
			}
		}

		return $deleted;
	}

	/**
	 * Deletes rows of one table.
	 *
	 * @param string $suffix Table suffix.
	 * @param string $hash Subject hash.
	 * @return int
	 */
	private function deleteFrom( string $suffix, string $hash ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table = MigrationRunner::table( $suffix );
		$query = $wpdb->prepare( 'DELETE FROM ' . $table . ' WHERE subject_hash = %s', $hash );

		if ( ! \is_string( $query ) ) {
			return 0;
		}

		$deleted = $wpdb->query( $query );

		return \is_int( $deleted ) ? $deleted : 0;
	}
}
