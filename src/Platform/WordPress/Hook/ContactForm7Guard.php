<?php
/**
 * Contact Form 7 integration.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Hooks `wpcf7_spam`; the posted data comes from CF7's own submission object.
 */
final class ContactForm7Guard extends SubmissionGuard {

	/**
	 * Registers the filter.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_filter( 'wpcf7_spam', array( $this, 'filter' ), 10, 2 );
	}

	/**
	 * Marks a CF7 submission as spam when the engine says so.
	 *
	 * @param bool  $spam Current spam flag.
	 * @param mixed $submission CF7 submission object (optional in some versions).
	 * @return bool
	 */
	public function filter( bool $spam, $submission = null ): bool {
		if ( $spam ) {
			return true;
		}

		return $this->isBlocked( $this->decide( SubmissionKind::ContactForm, $this->fields( $submission ) ) );
	}

	/**
	 * Extracts the posted fields from a CF7 submission object.
	 *
	 * @param mixed $submission Submission object.
	 * @return array<string,string>
	 */
	private function fields( $submission ): array {
		if ( ! \is_object( $submission ) || ! \method_exists( $submission, 'get_posted_data' ) ) {
			return array(
				'comment' => '',
				'email'   => '',
			);
		}

		$data  = $submission->get_posted_data();
		$plain = array();

		if ( \is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				if ( \is_string( $key ) && \is_string( $value ) ) {
					$plain[ $key ] = $value;
				}
			}
		}

		$content = \implode(
			"\n",
			\array_filter(
				$plain,
				static fn ( string $value, string $key ): bool => ! \str_contains( $key, 'email' ) && ! \str_contains( $key, 'name' ),
				\ARRAY_FILTER_USE_BOTH
			)
		);

		return array(
			'comment' => $content,
			'email'   => $plain['your-email'] ?? $plain['email'] ?? '',
		) + $plain;
	}
}
