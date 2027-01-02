<?php
/**
 * Third-party plugins the integration suite can exercise when they are installed (GAP-2/GAP-3).
 *
 * They are not dependencies of this plugin: they are the forms and the shop that this plugin hooks
 * into. A checkout that is nowhere to be seen proves nothing, so the suites that drive them skip
 * instead of failing when the plugin is absent — the add-on/`pro/` rule of ADR-116, applied to
 * somebody else's plugin.
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

namespace AntiSpam\Tests\Support;

use PHPUnit\Framework\TestCase;

/**
 * Where a third-party plugin lives and whether it is loaded.
 */
final class PluginPresence {

	/**
	 * Main file of each plugin, relative to the plugins directory.
	 *
	 * @var array<string,string>
	 */
	private const FILES = array(
		'woocommerce'    => 'woocommerce/woocommerce.php',
		'contact-form-7' => 'contact-form-7/wp-contact-form-7.php',
		'wpforms-lite'   => 'wpforms-lite/wpforms.php',
		'fluentform'     => 'fluentform/fluentform.php',
	);

	/**
	 * Absolute path of a plugin's main file, or null when it is not installed.
	 *
	 * @param string $slug Plugin slug.
	 * @return string|null
	 */
	public static function file( string $slug ): ?string {
		$relative = self::FILES[ $slug ] ?? '';
		$root     = \defined( 'WP_PLUGIN_DIR' ) ? \constant( 'WP_PLUGIN_DIR' ) : '';

		if ( '' === $relative || '' === $root ) {
			return null;
		}

		$path = $root . '/' . $relative;

		return \is_readable( $path ) ? $path : null;
	}

	/**
	 * Whether a plugin is installed in this WordPress.
	 *
	 * @param string $slug Plugin slug.
	 * @return bool
	 */
	public static function installed( string $slug ): bool {
		return null !== self::file( $slug );
	}

	/**
	 * Whether a plugin is installed *and* loaded in this PHP process.
	 *
	 * Loading is a separate question from installation: the integration bootstrap requires the plugin
	 * only when its file exists, and a test that needs its classes has to check both.
	 *
	 * @param string $slug Plugin slug.
	 * @return bool
	 */
	public static function loaded( string $slug ): bool {
		return self::installed( $slug ) && \defined( self::constant( $slug ) );
	}

	/**
	 * Skips the test unless the plugin is loaded.
	 *
	 * @param TestCase $test Test case.
	 * @param string   $slug Plugin slug.
	 * @return void
	 */
	public static function skipUnless( TestCase $test, string $slug ): void {
		if ( self::loaded( $slug ) ) {
			return;
		}

		$test::markTestSkipped( 'The ' . $slug . ' plugin is not installed in this WordPress: it is what the guard hooks into (GAP-2/GAP-3).' );
	}

	/**
	 * A constant that only exists once the plugin's main file has been loaded.
	 *
	 * @param string $slug Plugin slug.
	 * @return string
	 */
	private static function constant( string $slug ): string {
		return match ( $slug ) {
			'woocommerce'    => 'WC_VERSION',
			'contact-form-7' => 'WPCF7_VERSION',
			'wpforms-lite'   => 'WPFORMS_VERSION',
			'fluentform'     => 'FLUENTFORM_VERSION',
			default          => '__ANTISPAM_NEVER_DEFINED__',
		};
	}
}
