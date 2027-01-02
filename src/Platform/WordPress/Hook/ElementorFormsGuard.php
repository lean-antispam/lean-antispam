<?php
/**
 * Elementor Pro forms integration.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Hooks `elementor_pro/forms/validation`; the record exposes fields and a validation error bag.
 */
final class ElementorFormsGuard extends SubmissionGuard {

	/**
	 * Registers the action.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'elementor_pro/forms/validation', array( $this, 'validate' ), 10, 3 );
	}

	/**
	 * Adds a validation error when the submission looks automated.
	 *
	 * @param mixed $record Form record with `get()` and `add_error()`.
	 * @param mixed $ajaxHandler Handler (unused).
	 * @param mixed $field Field (unused).
	 * @return void
	 */
	public function validate( $record = null, $ajaxHandler = null, $field = null ): void {
		unset( $ajaxHandler, $field );

		if ( ! \is_object( $record ) || ! \method_exists( $record, 'get' ) ) {
			return;
		}

		$fields = array();
		$raw    = $record->get( 'fields' );

		if ( \is_array( $raw ) ) {
			foreach ( $raw as $item ) {
				if ( \is_array( $item ) && isset( $item['id'], $item['value'] ) && \is_string( $item['id'] ) ) {
					$fields[ $item['id'] ] = \is_string( $item['value'] ) ? $item['value'] : '';
				}
			}
		}

		$content = \implode( "\n", $fields );

		$decision = $this->decide(
			SubmissionKind::ContactForm,
			array(
				'comment' => $content,
				'email'   => $fields['email'] ?? '',
			) + $fields
		);

		if ( ! $this->isBlocked( $decision ) && ! $this->needsReview( $decision ) ) {
			return;
		}

		if ( \method_exists( $record, 'add_error' ) ) {
			$record->add_error( 'antispam_blocked', $this->message() );
		}
	}
}
