<?php
/**
 * The one place admin screens and handlers read the request (docs/ARCHITECTURE.md, tests/Arch).
 *
 * Superglobals are confined to `Platform/WordPress/Adapter/` on purpose: everything above gets typed,
 * sanitised values, and a screen cannot forget `wp_unslash()` because it never touches `$_POST`.
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Adapter;

/**
 * Thin, boring and sanitising: names in, safe scalars out.
 */
final class WpRequestReader {

	/**
	 * A sanitised string from the body, empty when absent or not a string.
	 *
	 * @param string $name Field name.
	 * @return string
	 */
	public function postString( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller verifies the nonce; the value is unslashed here and sanitised on the next line, which the sniff cannot see through a local variable.
		$raw = \wp_unslash( $_POST[ $name ] ?? '' );

		return \is_string( $raw ) ? \sanitize_text_field( $raw ) : '';
	}

	/**
	 * A sanitised key from the body, empty when absent or not a string.
	 *
	 * @param string $name Field name.
	 * @return string
	 */
	public function postKey( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller verifies the nonce; the value is unslashed here and sanitised below, which the sniff cannot see through a local variable.
		$raw = \wp_unslash( $_POST[ $name ] ?? '' );

		return \is_string( $raw ) ? \sanitize_key( $raw ) : '';
	}

	/**
	 * A sanitised key from the query string, empty when absent.
	 *
	 * @param string $name Query argument name.
	 * @return string
	 */
	public function queryValue( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- display-only flags, nothing is written on this path; unslashed here and sanitised below.
		$raw = \wp_unslash( $_GET[ $name ] ?? '' );

		return \is_string( $raw ) ? \sanitize_key( $raw ) : '';
	}

	/**
	 * Whether the query string carries a flag.
	 *
	 * @param string $name Query argument name.
	 * @return bool
	 */
	public function hasQueryFlag( string $name ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only flags; nothing is written on this path.
		return isset( $_GET[ $name ] );
	}

	/**
	 * Client address as the server reports it — never a forwarded header, which the caller controls.
	 *
	 * @return string
	 */
	public function remoteAddress(): string {
		return $this->serverString( 'REMOTE_ADDR' );
	}

	/**
	 * Upper-case HTTP method.
	 *
	 * @return string
	 */
	public function method(): string {
		$method = \strtoupper( $this->serverString( 'REQUEST_METHOD' ) );

		return '' === $method ? 'GET' : $method;
	}

	/**
	 * Request path, query string included.
	 *
	 * @return string
	 */
	public function requestUri(): string {
		return $this->serverString( 'REQUEST_URI' );
	}

	/**
	 * Declared user agent, empty when the client sent none.
	 *
	 * @return string
	 */
	public function userAgent(): string {
		return $this->serverString( 'HTTP_USER_AGENT' );
	}

	/**
	 * One sanitised server variable.
	 *
	 * @param string $name Variable name.
	 * @return string
	 */
	private function serverString( string $name ): string {
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- unslashed here and sanitised on the next line, which the sniff cannot see through a local variable.
		$raw = \wp_unslash( $_SERVER[ $name ] ?? '' );

		return \is_string( $raw ) ? \sanitize_text_field( $raw ) : '';
	}

	/**
	 * A positive integer query argument, zero when absent or not a number.
	 *
	 * @param string $name Query argument name.
	 * @return int
	 */
	public function queryInt( string $name ): int {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display-only counters; nothing is written on this path.
		$raw = $_GET[ $name ] ?? '';

		return \is_scalar( $raw ) ? \max( 0, (int) $raw ) : 0;
	}

	/**
	 * The uploaded file a form posted, or null when the field carried none.
	 *
	 * Only the shape is normalised here — name, temporary path and the upload error — so the caller can
	 * refuse a failed upload before reading anything. The temporary path is never used as an option or
	 * a file name.
	 *
	 * @param string $name Field name.
	 * @return array{name:string,tmp:string,error:int}|null
	 */
	public function uploadedFile( string $name ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing,WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the caller verifies the nonce; the values are cast and sanitised below, and the temporary path is used only to read the upload.
		$file = $_FILES[ $name ] ?? null;

		if ( ! \is_array( $file ) || \is_array( $file['tmp_name'] ?? null ) ) {
			return null;
		}

		$tmp = (string) ( $file['tmp_name'] ?? '' );

		if ( '' === $tmp ) {
			return null;
		}

		return array(
			'name'  => \sanitize_file_name( (string) ( $file['name'] ?? '' ) ),
			'tmp'   => $tmp,
			'error' => (int) ( $file['error'] ?? 0 ),
		);
	}
}
