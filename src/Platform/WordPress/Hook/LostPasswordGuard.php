<?php
/**
 * Password reset request guard.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;
use WP_Error;

/**
 * Hooks `lostpassword_errors` (WP 5.5+) so password-reset spam never reaches the mailer.
 */
final class LostPasswordGuard extends SubmissionGuard {

	/**
	 * Registers the filter.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_filter( 'lostpassword_errors', array( $this, 'filter' ), 10, 2 );
	}

	/**
	 * Adds an error when the reset request looks automated.
	 *
	 * @param WP_Error $errors Current errors.
	 * @param mixed    $userData User object or false.
	 * @return WP_Error
	 */
	public function filter( WP_Error $errors, $userData = null ): WP_Error {
		$email = \is_object( $userData ) && isset( $userData->user_email ) && \is_string( $userData->user_email )
			? $userData->user_email
			: '';

		$decision = $this->decide(
			SubmissionKind::ContactForm,
			array(
				'email'   => $email,
				'comment' => '',
			)
		);

		if ( $this->isBlocked( $decision ) ) {
			$errors->add( 'antispam_blocked', $this->message() );
		}

		return $errors;
	}
}
