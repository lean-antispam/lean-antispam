<?php
/**
 * Comment submission guard.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Hooks `pre_comment_approved`, the only filter that can turn a comment into spam/pending.
 */
final class CommentGuard extends SubmissionGuard {

	/**
	 * Registers the filter.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_filter( 'pre_comment_approved', array( $this, 'filter' ), 10, 2 );
	}

	/**
	 * Filters a comment before it is stored.
	 *
	 * @param int|string|\WP_Error $approved Current approval state.
	 * @param array<string,mixed>  $commentData Comment data.
	 * @return int|string|\WP_Error
	 */
	public function filter( $approved, array $commentData ) {
		$fields = array(
			'comment' => \is_string( $commentData['comment_content'] ?? null ) ? $commentData['comment_content'] : '',
			'email'   => \is_string( $commentData['comment_author_email'] ?? null ) ? $commentData['comment_author_email'] : '',
		);

		foreach ( array( 'antispam_hp', 'website_url_confirm', 'antispam_ts' ) as $field ) {
			if ( isset( $commentData[ $field ] ) && \is_string( $commentData[ $field ] ) ) {
				$fields[ $field ] = $commentData[ $field ];
			}
		}

		$decision = $this->decide( SubmissionKind::Comment, $fields );

		if ( $this->isBlocked( $decision ) ) {
			return 'spam';
		}

		if ( $this->needsReview( $decision ) ) {
			return 0;
		}

		return $approved;
	}
}
