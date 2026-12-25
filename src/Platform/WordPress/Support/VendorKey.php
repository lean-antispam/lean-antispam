<?php
/**
 * The vendor's public key and the revocation files it signs — free-plugin infrastructure (ADR-084).
 *
 * @package AntiSpam\Platform\WordPress
 */

declare( strict_types = 1 );

namespace AntiSpam\Platform\WordPress\Support;

/**
 * The dataset channel verifies downloaded revocations with this key even on Free, so the key and the
 * paths travel with the free plugin; the add-on only reads them. Extracted from
 * `Adapter\WpLicenseProvider` when the licence moved out (ADR-084) — the values and file names are
 * unchanged, because they are contract with builds already in the wild.
 */
final class VendorKey {

	/**
	 * Bundled public key, at the plugin root next to `lean-antispam.php` (ADR-096).
	 */
	public const KEY_FILE = 'license-key.pub';

	/**
	 * SHA-256 of the key this build shipped with (ADR-114).
	 *
	 * The digest, not the key, is the pin: a replaced `license-key.pub` stops verifying anything and
	 * the site reports `Invalid` instead of quietly licensing itself. `release:check` fails when the
	 * file and this value disagree, and `bin/build-package.sh --licence-key=` rewrites both together
	 * for a white-label build — a host cannot point the plugin at its own key at runtime any more,
	 * which is exactly the point.
	 */
	public const PINNED = '609d4fd2cbbedafdbb0eceb379cfa6cac1ea764c7338b8038735632435ea04d5';

	/**
	 * Public key the build was shipped with, or an empty string.
	 *
	 * Read from the artifact and nowhere else: the old `ANTISPAM_LICENSE_PUBLIC_KEY` constant is gone
	 * (ADR-114), because a line in `wp-config.php` was the one bypass that survived plugin updates.
	 * Without the file no key can verify, so `release:check` fails a build that lost it.
	 *
	 * @return string
	 */
	public static function shipped(): string {
		$path = self::dir() . '/' . self::KEY_FILE;

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local file next to the plugin, not a remote URL.
		return \is_readable( $path ) ? \trim( (string) \file_get_contents( $path ) ) : '';
	}

	/**
	 * Whether a key is the one this build was published with.
	 *
	 * @param string $key Base64url Ed25519 public key.
	 * @return bool
	 */
	public static function pinned( string $key ): bool {
		return '' !== $key && \hash_equals( self::PINNED, \hash( 'sha256', \trim( $key ) ) );
	}

	/**
	 * Whether the key file on disk is not the one this build shipped with.
	 *
	 * @return bool
	 */
	public static function tampered(): bool {
		$key = self::shipped();

		return '' !== $key && ! self::pinned( $key );
	}

	/**
	 * Path of the bundled revocation list.
	 *
	 * @return string
	 */
	public static function revocationPath(): string {
		return self::dir() . '/datasets/revoked-licenses.json';
	}

	/**
	 * Path of the revocation list the update channel wrote, in the datasets directory.
	 *
	 * Separate from the bundled file on purpose: what shipped with the release stays byte for byte
	 * what was reviewed, and a downloaded list can be deleted without touching it (ADR-074).
	 *
	 * @return string
	 */
	public static function downloadedRevocationPath(): string {
		return self::dir() . '/datasets/revoked-licenses.downloaded.json';
	}

	/**
	 * Plugin root as this build knows it.
	 *
	 * @return string
	 */
	private static function dir(): string {
		return \defined( 'ANTISPAM_DIR' ) ? \constant( 'ANTISPAM_DIR' ) : \dirname( __DIR__, 4 );
	}
}
