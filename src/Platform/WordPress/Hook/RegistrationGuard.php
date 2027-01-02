<?php
/**
 * User registration guard.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;
use AntiSpam\Platform\WordPress\Adapter\WpRequestFactory;
use WP_Error;

/**
 * Hooks `registration_errors`, which can veto a registration with a translated message.
 */
final class RegistrationGuard extends SubmissionGuard {

	/**
	 * Registers the filter.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_filter( 'registration_errors', array( $this, 'filter' ), 10, 3 );
	}

	/**
	 * Adds an error when the registration looks automated.
	 *
	 * @param WP_Error $errors Current errors.
	 * @param string   $sanitizedLogin Sanitised login name.
	 * @param string   $userEmail Submitted email.
	 * @return WP_Error
	 */
	public function filter( WP_Error $errors, string $sanitizedLogin = '', string $userEmail = '' ): WP_Error {
		unset( $sanitizedLogin );

		$fields = \array_merge(
			array(
				'email'   => $userEmail,
				'comment' => '',
			),
			$this->requests->postedFields( WpRequestFactory::trapFields() )
		);

		$decision = $this->decide( SubmissionKind::Registration, $fields );

		if ( $this->isBlocked( $decision ) || $this->needsReview( $decision ) ) {
			$errors->add( 'antispam_blocked', $this->message() );
		}

		return $errors;
	}
}
