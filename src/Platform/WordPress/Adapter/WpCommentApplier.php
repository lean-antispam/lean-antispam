<?php
/**
 * The three comment actions a cleanup can apply, in one place (ADR-101).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

/**
 * Both callers — the add-on's `admin-post` handler and `wp antispam cleanup` — need exactly these
 * three calls, and both must treat the platform's answer as the verdict. Keeping them here means the
 * command and the screen can never disagree about what "trash" means.
 *
 * Why these functions:
 *
 * - `wp_spam_comment()` marks the comment as spam and stores the previous status, so it is reversible
 *   and sends nobody an email;
 * - `wp_trash_comment()` puts it in the WordPress trash, which empties itself after `EMPTY_TRASH_DAYS`;
 * - `wp_delete_comment( $id, true )` is the only irreversible one, so it is never the default.
 */
final class WpCommentApplier {

	/**
	 * Mark as spam: reversible.
	 */
	public const MODE_SPAM = 'spam';

	/**
	 * Move to trash: reversible until the trash empties.
	 */
	public const MODE_TRASH = 'trash';

	/**
	 * Permanent delete.
	 */
	public const MODE_DELETE = 'delete';

	/**
	 * Every supported mode, in the order the UI shows them (least destructive first).
	 *
	 * @return list<string>
	 */
	public static function modes(): array {
		return array( self::MODE_SPAM, self::MODE_TRASH, self::MODE_DELETE );
	}

	/**
	 * Applies one mode to one comment.
	 *
	 * @param int    $commentId Comment identifier.
	 * @param string $mode Spam, trash or delete.
	 * @return bool Whether the platform accepted the change.
	 */
	public function apply( int $commentId, string $mode ): bool {
		if ( $commentId < 1 ) {
			return false;
		}

		return match ( $mode ) {
			self::MODE_SPAM => \function_exists( 'wp_spam_comment' ) && \wp_spam_comment( $commentId ),
			self::MODE_TRASH => \function_exists( 'wp_trash_comment' ) && \wp_trash_comment( $commentId ),
			self::MODE_DELETE => \function_exists( 'wp_delete_comment' ) && \wp_delete_comment( $commentId, true ),
			default => false,
		};
	}
}
