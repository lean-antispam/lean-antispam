<?php
/**
 * Bootstrap for the integration suite (T6): the real WordPress test library, the real database.
 *
 * Reached from tests/bootstrap.php whenever WP_TESTS_DIR is set, which bin/wp-tests-env.sh does.
 * The unit shims must not load here: they define functions WordPress already provides.
 *
 * @package AntiSpam\Tests\Integration
 */

declare( strict_types = 1 );

$antispam_tests_dir = (string) \getenv( 'WP_TESTS_DIR' );

if ( '' === $antispam_tests_dir || ! \is_readable( $antispam_tests_dir . '/includes/functions.php' ) ) {
	\fwrite( STDERR, "FAIL WP_TESTS_DIR is not set or does not hold the WP test library; run `bin/wp-tests-env.sh --run` instead of phpunit.\n" );
	exit( 1 );
}

if ( ! \defined( 'ANTISPAM_ROOT' ) ) {
	\define( 'ANTISPAM_ROOT', \dirname( __DIR__, 2 ) );
	\define( 'ANTISPAM_TESTS_DIR', \dirname( __DIR__ ) );
}

// The library looks for wp-tests-config.php next to itself by default; ours lives in the prefix that
// bin/wp-tests-env.sh owns, because it encodes the database and the ABSPATH of the served core.
if ( ! \defined( 'WP_TESTS_CONFIG_FILE_PATH' ) ) {
	$antispam_config = (string) \getenv( 'WP_TESTS_CONFIG_FILE_PATH' );

	if ( '' !== $antispam_config && \is_readable( $antispam_config ) ) {
		\define( 'WP_TESTS_CONFIG_FILE_PATH', $antispam_config );
	}
}

require_once ANTISPAM_ROOT . '/vendor/autoload.php';

// ADR-116: the add-on may be in its own repository; `ANTISPAM_PRO_DIR` names it, and the suites
// that need it are skipped instead of failing when it is absent (tests/Support/AddonPresence.php).
$antispam_pro_dir = \AntiSpam\Tests\Support\AddonPresence::resolve( ANTISPAM_ROOT );

if ( null !== $antispam_pro_dir && ! \defined( 'ANTISPAM_PRO_DIR' ) ) {
	\define( 'ANTISPAM_PRO_DIR', $antispam_pro_dir );
}

require_once $antispam_tests_dir . '/includes/functions.php';

/*
 * Load the plugin the way WordPress does — through muplugins_loaded, so PlatformBootstrap::boot()
 * runs and the lifecycle hooks are the ones a site owner gets. Activation is not run by the test
 * library: tests call Installer::activate() themselves, which is the path being measured.
 */
\tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require_once ANTISPAM_ROOT . '/lean-antispam.php';

		/*
		 * The add-on is a second plugin on a real site, and three integration suites exercise it
		 * (lists, CSV export, proof of work). Loading it here is what makes the stand match that
		 * site; without it those classes do not exist and every Pro test errors out (ADR-084).
		 * When the add-on is not in this tree (ADR-116) it is simply absent, and those suites skip.
		 */
		if ( \defined( 'ANTISPAM_PRO_DIR' ) ) {
			require_once ANTISPAM_PRO_DIR . '/autoload.php';
			require_once ANTISPAM_PRO_DIR . '/lean-antispam-pro.php';
		}

		/*
		 * The third-party plugins this one hooks into (GAP-2/GAP-3): WooCommerce checkout, and the
		 * four form plugins. Each is required only when its file is installed in this WordPress, so a
		 * checkout without them skips the suites instead of failing — the ADR-116 rule applied to
		 * somebody else's plugin (tests/Support/PluginPresence.php).
		 */
		foreach ( array( 'woocommerce', 'contact-form-7', 'wpforms-lite', 'fluentform' ) as $antispam_plugin ) {
			$antispam_plugin_file = \AntiSpam\Tests\Support\PluginPresence::file( $antispam_plugin );

			if ( null !== $antispam_plugin_file ) {
				require_once $antispam_plugin_file;
			}
		}
	}
);

require_once $antispam_tests_dir . '/includes/bootstrap.php';
