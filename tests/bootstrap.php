<?php
/**
 * PHPUnit bootstrap for unit and architecture suites: composer autoload + path constants.
 *
 * WordPress is deliberately not loaded here. Integration tests (stage S3) get their own
 * bootstrap that boots the WP test suite via wp-env.
 *
 * @package AntiSpam\Tests
 */

declare( strict_types = 1 );

/*
 * Integration tests boot WordPress itself, so they own the whole bootstrap: the shims below would
 * collide with the real functions. bin/wp-tests-env.sh is the only supported way in (it exports
 * WP_TESTS_DIR); everything else stays WordPress-free on purpose.
 */
if ( false !== getenv( 'WP_TESTS_DIR' ) ) {
	require __DIR__ . '/Integration/bootstrap.php';

	return;
}

$antispam_root = dirname( __DIR__ );

require_once $antispam_root . '/vendor/autoload.php';

if ( ! defined( 'ABSPATH' ) ) {
	// Allows unit tests to include guarded files without loading WordPress, including `pro/autoload.php`.
	define( 'ABSPATH', $antispam_root . '/' );
}

// The add-on lives outside `src/` (ADR-084) and, since ADR-116, may live in its own repository:
// `ANTISPAM_PRO_DIR` names that checkout, and `<root>/pro` is used when it is there. Its own
// four-line autoloader is what tests load too, so a pro class that cannot be found fails here
// exactly as it would on a real site. Without the add-on the paid suites skip themselves.
$antispam_pro_dir = \AntiSpam\Tests\Support\AddonPresence::resolve( $antispam_root );

if ( null !== $antispam_pro_dir ) {
	define( 'ANTISPAM_PRO_DIR', $antispam_pro_dir );
	require_once $antispam_pro_dir . '/autoload.php';

	// The suites run as an install that has the add-on activated, because that is the build the paid
	// gates exist for. A test that needs the free-only state resets the registry itself.
	\AntiSpam\Core\Support\EntitlementRegistry::declareRows( \AntiSpam\Pro\PlanTable::rows() );
}

if ( ! defined( 'ANTISPAM_ROOT' ) ) {
	define( 'ANTISPAM_ROOT', $antispam_root );
	define( 'ANTISPAM_TESTS_DIR', __DIR__ );
}

// Minimal class/function shims for platform classes Brain Monkey cannot mock.
require_once __DIR__ . '/Support/wp-tests-shim.php';
require_once __DIR__ . '/Support/wp-shims.php';
require_once __DIR__ . '/Support/wp-functions.php';
require_once __DIR__ . '/Support/WpRestRequestShim.php';
require_once __DIR__ . '/Support/WpRestResponseShim.php';

// The payment site's pure locale tables live in `account/` (a separate Composer root, so not in our
// autoloader) and are loaded by `LocaleParityTest` through `require_once`. Conditional on purpose:
// the public tree ships neither `account/` nor that test, and a hard require would break it.
foreach ( array( 'Locales.php', 'SiteLocales.php' ) as $antispam_account_table ) {
	$antispam_account_file = \dirname( __DIR__ ) . '/account/app/Support/' . $antispam_account_table;
	if ( \is_file( $antispam_account_file ) ) {
		require_once $antispam_account_file;
	}
}
unset( $antispam_account_table, $antispam_account_file );
