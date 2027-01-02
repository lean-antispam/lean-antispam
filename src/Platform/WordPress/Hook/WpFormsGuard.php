<?php
/**
 * WPForms integration.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Hooks `wpforms_process`; errors are attached to the form's header slot.
 */
final class WpFormsGuard extends SubmissionGuard {

	/**
	 * Registers the action.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'wpforms_process', array( $this, 'validate' ), 10, 3 );
	}

	/**
	 * Adds a form-level error when the submission looks automated.
	 *
	 * @param array<int|string,mixed> $fields Submitted fields (WPForms passes a list of field arrays).
	 * @param array<string,mixed>     $entry Entry metadata.
	 * @param array<string,mixed>     $formData Form definition.
	 * @return void
	 */
	public function validate( array $fields = array(), array $entry = array(), array $formData = array() ): void {
		$values = array();

		foreach ( $fields as $field ) {
			if ( ! \is_array( $field ) ) {
				continue;
			}

			$name            = \is_string( $field['name'] ?? null ) ? $field['name'] : '';
			$value           = \is_string( $field['value'] ?? null ) ? $field['value'] : '';
			$values[ $name ] = $value;
		}

		$decision = $this->decide(
			SubmissionKind::ContactForm,
			array(
				'comment' => \implode( "\n", $values ),
				'email'   => $values['Email'] ?? $values['email'] ?? '',
			) + $values
		);

		if ( ! $this->isBlocked( $decision ) && ! $this->needsReview( $decision ) ) {
			return;
		}

		$formId = \is_numeric( $formData['id'] ?? null ) ? (int) $formData['id'] : 0;

		if ( $formId < 1 || ! \function_exists( 'wpforms' ) ) {
			return;
		}

		$wpforms = \wpforms();

		if ( ! \is_object( $wpforms ) ) {
			return;
		}

		// WPForms reaches its objects through `__get` without `__isset`, so `isset( $wpforms->process )`
		// is false on the real plugin and the guard would return before adding anything (found by the
		// integration suite against WPForms Lite 2.0.6). `obj()` is the accessor that plugin documents.
		$process = \method_exists( $wpforms, 'obj' ) ? $wpforms->obj( 'process' ) : ( $wpforms->process ?? null );

		if ( ! \is_object( $process ) || ! \property_exists( $process, 'errors' ) || ! \is_array( $process->errors ) ) {
			return;
		}

		$errors                      = $process->errors;
		$errors[ $formId ]['header'] = $this->message();
		$process->errors             = $errors;
	}
}
