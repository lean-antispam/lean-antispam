<?php
/**
 * Gravity Forms integration.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Hooks `gform_entry_is_spam`, which Gravity Forms evaluates before saving the entry.
 */
final class GravityFormsGuard extends SubmissionGuard {

	/**
	 * Registers the filter.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_filter( 'gform_entry_is_spam', array( $this, 'filter' ), 10, 3 );
	}

	/**
	 * Marks the entry as spam when the engine says so.
	 *
	 * @param bool                $isSpam Current verdict.
	 * @param array<string,mixed> $form Form definition.
	 * @param array<string,mixed> $entry Submitted entry.
	 * @return bool
	 */
	public function filter( bool $isSpam = false, array $form = array(), array $entry = array() ): bool {
		if ( $isSpam ) {
			return true;
		}

		$values = array();

		foreach ( $entry as $key => $value ) {
			if ( \is_string( $value ) && ! \str_starts_with( $key, 'gform_' ) ) {
				$values[ $key ] = $value;
			}
		}

		unset( $form );

		$decision = $this->decide(
			SubmissionKind::ContactForm,
			array(
				'comment' => \implode( "\n", $values ),
				'email'   => $values['email'] ?? $values['your-email'] ?? '',
			) + $values
		);

		return $this->isBlocked( $decision ) || $this->needsReview( $decision );
	}
}
