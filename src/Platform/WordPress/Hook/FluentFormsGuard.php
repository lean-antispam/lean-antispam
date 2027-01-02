<?php
/**
 * Fluent Forms integration.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Hooks Fluent's per-field validation filter and returns a message to reject the field.
 */
final class FluentFormsGuard extends SubmissionGuard {

	/**
	 * Registers the filter for text inputs (the field type most spammed).
	 *
	 * @return void
	 */
	public function register(): void {
		\add_filter( 'fluentform/validate_input_item_input_text', array( $this, 'validate' ), 10, 5 );
	}

	/**
	 * Returns an error message, or the original errors when the submission looks human.
	 *
	 * @param mixed               $errors Current errors.
	 * @param array<string,mixed> $field Field definition.
	 * @param array<string,mixed> $formData Whole submission.
	 * @param mixed               $form Form model.
	 * @param mixed               $fieldName Field name.
	 * @return mixed
	 */
	public function validate( $errors = null, array $field = array(), array $formData = array(), $form = null, $fieldName = null ) {
		unset( $form, $fieldName );

		$values = array();

		foreach ( $formData as $key => $value ) {
			if ( \is_string( $value ) ) {
				$values[ $key ] = $value;
			}
		}

		$name            = \is_string( $field['name'] ?? null ) ? $field['name'] : 'message';
		$values['field'] = $name;

		$decision = $this->decide(
			SubmissionKind::ContactForm,
			array(
				'comment' => \implode( "\n", $values ),
				'email'   => $values['email'] ?? '',
			) + $values
		);

		if ( ! $this->isBlocked( $decision ) && ! $this->needsReview( $decision ) ) {
			return $errors;
		}

		return $this->message();
	}
}
