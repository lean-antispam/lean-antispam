<?php
/**
 * Reads history that predates the plugin: comments and users (P7.3).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

// phpcs:disable WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- plugin-owned/core table names; every value is bound.

namespace AntiSpam\Platform\WordPress\Adapter;

use AntiSpam\Core\Contract\HistorySourceInterface;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\EmailAddress;
use AntiSpam\Core\Domain\HistoryKind;
use AntiSpam\Core\Domain\HistorySlice;
use AntiSpam\Core\Domain\IpAddress;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Core\Domain\SubmissionId;
use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Core\Domain\UserAgent;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Why one prepared `SELECT id` plus one `get_comments()/get_users()` call per page instead of
 * `WP_Comment_Query` with `offset`:
 *
 * - A cleanup deletes the rows the scan walks. `OFFSET 100` after the first hundred deletions skips
 *   a hundred rows nobody looked at; `WHERE comment_ID > :last` cannot.
 * - The keyset read is a primary-key range with `LIMIT`, so it stays ~1 ms per page at 100k rows,
 *   while `SQL_CALC_FOUND_ROWS` / `no_found_rows=false` would sort or count the whole table.
 * - Hydration stays inside the WordPress API (`get_comments()` accepts `comment__in`), so this
 *   adapter only owns the identifier query — no row shape is re-implemented here.
 *
 * ADR-047 set the precedent for a targeted `$wpdb` read in a platform adapter (`WpRateLimiter`),
 * and the sniff exceptions above are the same ones, narrowed to this file.
 *
 * Orders are **not** scanned yet: the WooCommerce source ships with the order applier (session 2 of
 * P7.3), because reading them without the matching trash-only applier would be a feature nobody can
 * finish using.
 */
final class WpHistorySource implements HistorySourceInterface {

	/**
	 * Comment statuses a scan may look at: approved and held for moderation. Spam and trash are
	 * already dealt with — rescanning them would only spend time.
	 */
	private const COMMENT_STATUSES = array( 'approve', 'hold' );

	/**
	 * Comment approval column values that match the statuses above.
	 */
	private const COMMENT_APPROVED = "'1','0'";

	/**
	 * Upper bound per page, whatever a caller asks for.
	 */
	public const MAX_LIMIT = 500;

	/**
	 * Histories this adapter can read right now.
	 *
	 * @return list<HistoryKind>
	 */
	public function kinds(): array {
		return array( HistoryKind::Comment, HistoryKind::User );
	}

	/**
	 * One page of history, starting after a cursor.
	 *
	 * @param HistoryKind $kind Which history to read.
	 * @param int|null    $after Last identifier seen, null for the first page.
	 * @param int         $limit Maximum rows.
	 * @return HistorySlice
	 */
	public function page( HistoryKind $kind, ?int $after, int $limit ): HistorySlice {
		$limit = \max( 1, \min( $limit, self::MAX_LIMIT ) );

		return match ( $kind ) {
			HistoryKind::Comment => $this->comments( \max( 0, (int) $after ), $limit ),
			HistoryKind::User    => $this->users( \max( 0, (int) $after ), $limit ),
			HistoryKind::Order   => HistorySlice::empty(),
		};
	}

	/**
	 * Rough totals for the progress line.
	 *
	 * @param HistoryKind $kind Which history to count.
	 * @return int
	 */
	public function estimate( HistoryKind $kind ): int {
		return match ( $kind ) {
			HistoryKind::Comment => $this->estimateComments(),
			HistoryKind::User    => $this->estimateUsers(),
			HistoryKind::Order   => 0,
		};
	}

	/**
	 * One page of comments, ascending by ID.
	 *
	 * @param int $after Last identifier seen, 0 for the first page.
	 * @param int $limit Rows to read.
	 * @return HistorySlice
	 */
	private function comments( int $after, int $limit ): HistorySlice {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \property_exists( $wpdb, 'comments' ) || ! \method_exists( $wpdb, 'get_col' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return HistorySlice::empty();
		}

		$sql = 'SELECT comment_ID FROM ' . $wpdb->comments
			. ' WHERE comment_ID > %d AND comment_approved IN (' . self::COMMENT_APPROVED . ')'
			. ' ORDER BY comment_ID ASC LIMIT %d';

		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $after, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- bound above.
		$ids = $this->ids( $ids, $limit );

		if ( array() === $ids ) {
			return HistorySlice::empty();
		}

		$comments = \get_comments(
			array(
				'comment__in'               => $ids,
				'status'                    => self::COMMENT_STATUSES,
				'orderby'                   => 'comment_ID',
				'order'                     => 'ASC',
				'number'                    => \count( $ids ),
				'no_found_rows'             => true,
				'update_comment_meta_cache' => false,
				'update_comment_post_cache' => false,
			)
		);

		$rows = array();

		foreach ( (array) $comments as $comment ) {
			if ( $comment instanceof \WP_Comment ) {
				$rows[] = $this->commentSubmission( $comment );
			}
		}

		return new HistorySlice( $this->nonNull( $rows ), \count( $ids ) < $limit ? null : \max( $ids ) );
	}

	/**
	 * One page of users, ascending by ID.
	 *
	 * @param int $after Last identifier seen, 0 for the first page.
	 * @param int $limit Rows to read.
	 * @return HistorySlice
	 */
	private function users( int $after, int $limit ): HistorySlice {
		global $wpdb;

		if ( ! \is_object( $wpdb ) || ! \property_exists( $wpdb, 'users' ) || ! \method_exists( $wpdb, 'get_col' ) || ! \method_exists( $wpdb, 'prepare' ) ) {
			return HistorySlice::empty();
		}

		$sql = 'SELECT ID FROM ' . $wpdb->users . ' WHERE ID > %d ORDER BY ID ASC LIMIT %d';

		$ids = $wpdb->get_col( $wpdb->prepare( $sql, $after, $limit ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- bound above.
		$ids = $this->ids( $ids, $limit );

		if ( array() === $ids ) {
			return HistorySlice::empty();
		}

		$users = \get_users(
			array(
				'include' => $ids,
				'orderby' => 'ID',
				'order'   => 'ASC',
				'number'  => \count( $ids ),
				'fields'  => 'all',
			)
		);

		$rows = array();

		foreach ( $users as $user ) {
			if ( $user instanceof \WP_User ) {
				$rows[] = $this->userSubmission( $user );
			}
		}

		return new HistorySlice( $this->nonNull( $rows ), \count( $ids ) < $limit ? null : \max( $ids ) );
	}

	/**
	 * Rough number of scannable comments.
	 *
	 * @return int
	 */
	private function estimateComments(): int {
		if ( ! \function_exists( 'wp_count_comments' ) ) {
			return 0;
		}

		$counts = \wp_count_comments();

		return $counts->approved + $counts->moderated;
	}

	/**
	 * Rough number of users.
	 *
	 * @return int
	 */
	private function estimateUsers(): int {
		if ( ! \function_exists( 'count_users' ) ) {
			return 0;
		}

		$counts = \count_users();

		return $counts['total_users'];
	}

	/**
	 * One comment, as a submission the live pipeline can score.
	 *
	 * @param \WP_Comment $comment Comment row from `get_comments()`.
	 * @return Submission
	 */
	private function commentSubmission( \WP_Comment $comment ): Submission {
		$message = $comment;

		return new Submission(
			SubmissionId::fromString( $message->comment_ID ),
			SubmissionKind::Comment,
			$this->ip( $message->comment_author_IP ),
			$this->email( $message->comment_author_email ),
			UserAgent::fromString( $message->comment_agent ),
			Content::fromString( $message->comment_content ),
			array(
				'history'      => HistoryKind::Comment->value,
				'author_name'  => $message->comment_author,
				'comment_type' => $message->comment_type,
				'post_id'      => $message->comment_post_ID,
			),
			$this->moment( $message->comment_date_gmt )
		);
	}

	/**
	 * One user, as a registration submission.
	 *
	 * @param \WP_User $user User row.
	 * @return Submission
	 */
	private function userSubmission( \WP_User $user ): Submission {
		$display = $user->display_name;

		return new Submission(
			SubmissionId::fromString( (string) $user->ID ),
			SubmissionKind::Registration,
			null,
			$this->email( $user->user_email ),
			UserAgent::fromString( null ),
			Content::fromString( '' !== $display ? $display : $user->user_login ),
			array(
				'history'    => HistoryKind::User->value,
				'user_login' => $user->user_login,
				'user_url'   => $user->user_url,
				'user_roles' => \implode( ',', $user->roles ),
				'registered' => $user->user_registered,
			),
			$this->moment( $user->user_registered )
		);
	}

	/**
	 * Sanitises a `get_col()` answer into a list of positive identifiers.
	 *
	 * @param mixed $raw Raw column.
	 * @param int   $limit Maximum identifiers to keep.
	 * @return list<int>
	 */
	private function ids( mixed $raw, int $limit ): array {
		$ids = array();

		foreach ( (array) $raw as $value ) {
			$id = (int) $value;

			if ( $id > 0 ) {
				$ids[] = $id;
			}

			if ( \count( $ids ) >= $limit ) {
				break;
			}
		}

		return $ids;
	}

	/**
	 * A valid address or nothing — a hostile string must not break the scan on row 40 000.
	 *
	 * @param string $raw Raw address.
	 * @return EmailAddress|null
	 */
	private function email( string $raw ): ?EmailAddress {
		return EmailAddress::isValid( $raw ) ? EmailAddress::fromString( $raw ) : null;
	}

	/**
	 * A valid address or nothing.
	 *
	 * @param string $raw Raw address.
	 * @return IpAddress|null
	 */
	private function ip( string $raw ): ?IpAddress {
		return IpAddress::isValid( $raw ) ? IpAddress::fromString( $raw ) : null;
	}

	/**
	 * A stored MySQL timestamp, read as UTC.
	 *
	 * @param string $raw `Y-m-d H:i:s`, empty when unknown.
	 * @return DateTimeImmutable
	 */
	private function moment( string $raw ): DateTimeImmutable {
		$utc = new DateTimeZone( 'UTC' );
		$at  = DateTimeImmutable::createFromFormat( 'Y-m-d H:i:s', $raw, $utc );

		return false === $at ? new DateTimeImmutable( '1970-01-01 00:00:00', $utc ) : $at;
	}

	/**
	 * Drops anything that is not a submission (defensive against a filtered `get_comments()`).
	 *
	 * @param array<int,mixed> $rows Rows.
	 * @return list<Submission>
	 */
	private function nonNull( array $rows ): array {
		$clean = array();

		foreach ( $rows as $row ) {
			if ( $row instanceof Submission ) {
				$clean[] = $row;
			}
		}

		return $clean;
	}
}
