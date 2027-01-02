<?php
/**
 * WooCommerce checkout guard (HPOS-safe: no order meta is written here).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Hook;

use AntiSpam\Core\Domain\SubmissionKind;

/**
 * Runs on `woocommerce_after_checkout_validation`, before the order is created.
 */
final class WooCheckoutGuard extends SubmissionGuard {

	/**
	 * Registers the action.
	 *
	 * @return void
	 */
	public function register(): void {
		\add_action( 'woocommerce_after_checkout_validation', array( $this, 'validate' ), 10, 2 );
	}

	/**
	 * Adds a checkout error when the order looks fraudulent.
	 *
	 * @param array<string,mixed> $data Posted checkout data.
	 * @param mixed               $errors WP_Error bag (unused, WooCommerce shows notices).
	 * @return void
	 */
	public function validate( array $data, $errors = null ): void {
		unset( $errors );

		$fields = array(
			'comment' => \is_string( $data['order_comments'] ?? null ) ? $data['order_comments'] : '',
			'email'   => \is_string( $data['billing_email'] ?? null ) ? $data['billing_email'] : '',
		);

		foreach ( array( 'antispam_hp', 'website_url_confirm', 'antispam_ts' ) as $field ) {
			if ( isset( $data[ $field ] ) && \is_string( $data[ $field ] ) ) {
				$fields[ $field ] = $data[ $field ];
			}
		}

		$decision = $this->decide( SubmissionKind::Checkout, $fields );

		if ( ! $this->isBlocked( $decision ) && ! $this->needsReview( $decision ) ) {
			return;
		}

		if ( \function_exists( 'wc_add_notice' ) ) {
			\wc_add_notice( $this->message( 'guard.checkout_blocked' ), 'error' );
		}
	}
}
