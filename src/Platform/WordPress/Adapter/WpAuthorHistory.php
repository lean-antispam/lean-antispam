<?php
/**
 * How many comments this address already got approved on this site (ADR-244).
 *
 * @package AntiSpam\Platform\WordPress\Adapter
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared -- the table name is WordPress's own; both values are bound.
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- WordPress's own comments table; every value is bound via $wpdb->prepare().

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Domain\EmailAddress;

/**
 * Reads what WordPress already stores — no new table, no second copy of the address, nothing to erase
 * on uninstall. The address is the one WordPress itself keeps on the comment; this query only counts.
 *
 * A missing database object or a failed query answers **zero**: the rule is an approval shortcut, and a
 * shortcut that cannot be read must never approve anything (ADR-010).
 */
final class WpAuthorHistory {

	/**
	 * Approved comments from this address.
	 *
	 * @param EmailAddress $email Normalised address.
	 * @return int
	 */
	public function approved( EmailAddress $email ): int {
		global $wpdb;

		if (
			! \is_object( $wpdb )
			|| ! \method_exists( $wpdb, 'prepare' )
			|| ! \method_exists( $wpdb, 'get_var' )
		) {
			return 0;
		}

		$table = isset( $wpdb->comments )
			? (string) $wpdb->comments
			: ( isset( $wpdb->prefix ) ? (string) $wpdb->prefix . 'comments' : '' );

		if ( '' === $table ) {
			return 0;
		}

		$query = $wpdb->prepare(
			'SELECT COUNT(*) FROM ' . $table . ' WHERE comment_approved = %s AND comment_author_email = %s',
			'1',
			$email->normalized()
		);

		return \is_string( $query ) ? \max( 0, (int) $wpdb->get_var( $query ) ) : 0;
	}
}
