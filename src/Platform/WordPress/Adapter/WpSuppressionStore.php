<?php
/**
 * Suppression store backed by the plugin's own table, keyed by hashed subject.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.DirectDatabaseQuery.SchemaChange
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned table names; every value is bound via $wpdb->prepare().

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\SuppressionStoreInterface;
use AntiSpam\Core\Domain\Context;
use AntiSpam\Core\Domain\Reason;
use AntiSpam\Core\Domain\Subject;
use AntiSpam\Platform\WordPress\Migration\MigrationRunner;
use Psr\Clock\ClockInterface;

/**
 * Every query goes through `$wpdb->prepare()`; only hashes are stored, never the raw subject.
 */
final class WpSuppressionStore implements SuppressionStoreInterface {

	/**
	 * Builds the store.
	 *
	 * @param ClockInterface $clock Injected clock.
	 * @param string         $salt Per-site salt for hashing subjects.
	 * @param int            $ttlDays Default lifetime in days, 0 for permanent.
	 */
	public function __construct(
		private readonly ClockInterface $clock,
		private readonly string $salt,
		private readonly int $ttlDays = 0
	) {
	}

	/**
	 * Whether the subject is suppressed for this site.
	 *
	 * @param Subject $subject Hashed subject.
	 * @param Context $context Ambient facts.
	 * @return bool
	 */
	public function isSuppressed( Subject $subject, Context $context ): bool {
		global $wpdb;

		unset( $context );

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'get_var' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return false;
		}

		$table = MigrationRunner::table( 'suppressions' );
		$now   = $this->clock->now()->format( 'Y-m-d H:i:s' );
		$query = $wpdb->prepare(
			'SELECT COUNT(1) FROM ' . $table . ' WHERE subject_hash = %s AND subject_kind = %s AND (expires_at IS NULL OR expires_at > %s)',
			$subject->hash( $this->salt ),
			$subject->kind(),
			$now
		);

		if ( ! \is_string( $query ) ) {
			return false;
		}

		$count = $wpdb->get_var( $query );

		return \is_numeric( $count ) && (int) $count > 0;
	}

	/**
	 * Adds (or refreshes) a suppression.
	 *
	 * @param Subject $subject Hashed subject.
	 * @param Context $context Ambient facts.
	 * @param Reason  $reason Why it was suppressed.
	 * @return void
	 */
	public function suppress( Subject $subject, Context $context, Reason $reason ): void {
		unset( $context );

		$this->suppressHash( $subject->hash( $this->salt ), $subject->kind(), $reason );
	}

	/**
	 * Suppresses a hash the site already holds — the decision log stores hashes, not subjects.
	 *
	 * The hash arrives already salted (it was written by `record()`), so it is stored as given: hashing
	 * it again would produce a value the pipeline never computes (ADR-076).
	 *
	 * @param string $hash Salted subject hash, 64 hex characters.
	 * @param string $kind Subject kind the hash belongs to, e.g. "ip".
	 * @param Reason $reason Why it was suppressed.
	 * @return void
	 */
	public function suppressHash( string $hash, string $kind, Reason $reason ): void {
		global $wpdb;

		if ( 1 !== \preg_match( '/^[a-f0-9]{64}$/', $hash ) || 1 !== \preg_match( '/^[a-z_]{2,16}$/', $kind ) ) {
			// A malformed hash would create a row that can never match; refuse instead of storing noise.
			return;
		}

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return;
		}

		$table = MigrationRunner::table( 'suppressions' );
		$now   = $this->clock->now();
		$stamp = $now->format( 'Y-m-d H:i:s' );

		// `$wpdb->prepare()` turns a PHP null into an empty string, which MySQL stores as
		// '0000-00-00 00:00:00' instead of NULL — so the NULL is written as a literal keyword.
		$query = $this->ttlDays > 0
			? $wpdb->prepare(
				'INSERT INTO ' . $table . ' (subject_hash, subject_kind, reason, created_at, expires_at) VALUES (%s, %s, %s, %s, %s)'
				. ' ON DUPLICATE KEY UPDATE reason = VALUES(reason), created_at = VALUES(created_at), expires_at = VALUES(expires_at)',
				$hash,
				$kind,
				$reason->value,
				$stamp,
				$now->modify( '+' . $this->ttlDays . ' days' )->format( 'Y-m-d H:i:s' )
			)
			: $wpdb->prepare(
				'INSERT INTO ' . $table . ' (subject_hash, subject_kind, reason, created_at, expires_at) VALUES (%s, %s, %s, %s, NULL)'
				. ' ON DUPLICATE KEY UPDATE reason = VALUES(reason), created_at = VALUES(created_at), expires_at = NULL',
				$hash,
				$kind,
				$reason->value,
				$stamp
			);

		if ( \is_string( $query ) ) {
			$wpdb->query( $query );
		}
	}

	/**
	 * Removes expired rows and rows older than the retention window.
	 *
	 * @param int $retentionDays Keep nothing older than this many days.
	 * @return int Number of deleted rows.
	 */
	public function purgeExpired( int $retentionDays = 90 ): int {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \method_exists( $wpdb, 'query' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return 0;
		}

		$table = MigrationRunner::table( 'suppressions' );
		$now   = $this->clock->now();

		$query = $wpdb->prepare(
			'DELETE FROM ' . $table . ' WHERE (expires_at IS NOT NULL AND expires_at <= %s) OR created_at <= %s',
			$now->format( 'Y-m-d H:i:s' ),
			$now->modify( '-' . \max( 1, $retentionDays ) . ' days' )->format( 'Y-m-d H:i:s' )
		);

		if ( ! \is_string( $query ) ) {
			return 0;
		}

		$deleted = $wpdb->query( $query );

		return \is_int( $deleted ) ? $deleted : 0;
	}
}
