<?php
/**
 * Minimal WP_REST_Response shim for tests.
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

if ( ! class_exists( 'WP_REST_Response' ) ) {
	/**
	 * Just enough of WP_REST_Response for controller tests.
	 */
	class WP_REST_Response {

		/**
		 * Builds a response.
		 *
		 * @param mixed $data Payload.
		 * @param int   $status HTTP status.
		 */
		public function __construct( private readonly mixed $data, private readonly int $status = 200 ) {
		}

		/**
		 * Payload.
		 *
		 * @return mixed
		 */
		public function get_data(): mixed {
			return $this->data;
		}

		/**
		 * HTTP status.
		 *
		 * @return int
		 */
		public function get_status(): int {
			return $this->status;
		}
	}
}
