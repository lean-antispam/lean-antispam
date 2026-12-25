<?php
/**
 * Minimal WordPress shims for tests (only what Brain Monkey cannot mock: classes and constants).
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

// Output format constant used by $wpdb::get_results().
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

// Time constants WordPress defines in wp-includes/default-constants.php.
foreach ( array(
	'MINUTE_IN_SECONDS' => 60,
	'HOUR_IN_SECONDS'   => 3600,
	'DAY_IN_SECONDS'    => 86400,
	'WEEK_IN_SECONDS'   => 604800,
) as $antispam_const => $antispam_value ) {
	if ( ! defined( $antispam_const ) ) {
		define( $antispam_const, $antispam_value );
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	/**
	 * Just enough of WP_Error for guard tests.
	 */
	class WP_Error {

		/**
		 * Collected errors.
		 *
		 * @var array<string, list<string>>
		 */
		private array $errors = array();

		/**
		 * Error data bags.
		 *
		 * @var array<string, array<string,mixed>>
		 */
		private array $data = array();

		/**
		 * Builds an error bag.
		 *
		 * @param string              $code Error code.
		 * @param string              $message Message.
		 * @param array<string,mixed> $data Error data.
		 */
		public function __construct( string $code = '', string $message = '', array $data = array() ) {
			if ( '' !== $code ) {
				$this->add( $code, $message, $data );
			}
		}

		/**
		 * Adds an error.
		 *
		 * @param string              $code Code.
		 * @param string              $message Message.
		 * @param array<string,mixed> $data Error data.
		 * @return void
		 */
		public function add( string $code, string $message, array $data = array() ): void {
			$this->errors[ $code ][] = $message;
			$this->data[ $code ]     = $data;
		}

		/**
		 * First error code.
		 *
		 * @return string
		 */
		public function get_error_code(): string {
			return \array_key_first( $this->errors ) ?? '';
		}

		/**
		 * First error data bag.
		 *
		 * @return array<string,mixed>
		 */
		public function get_error_data(): array {
			$code = \array_key_first( $this->data );

			return null === $code ? array() : $this->data[ $code ];
		}

		/**
		 * Error codes.
		 *
		 * @return list<string>
		 */
		public function get_error_codes(): array {
			return \array_keys( $this->errors );
		}

		/**
		 * First message of a code.
		 *
		 * @param string $code Code.
		 * @return string
		 */
		public function get_error_message( string $code = '' ): string {
			$code = '' === $code ? ( \array_key_first( $this->errors ) ?? '' ) : $code;

			return $this->errors[ $code ][0] ?? '';
		}

		/**
		 * Whether any error is present.
		 *
		 * @return bool
		 */
		public function has_errors(): bool {
			return array() !== $this->errors;
		}
	}
}
