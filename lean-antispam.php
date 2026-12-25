<?php
/**
 * Plugin Name:       Lean Anti-Spam
 * Plugin URI:        https://github.com/masteritua/lean-antispam
 * Description:       Local-first anti-spam for WordPress: honeypot, timing, rate limits and bundled datasets. No cloud calls, no API key, no visitor data leaves the site.
 * Version:           1.2.0
 * Requires at least: 6.4
 * Requires PHP:      8.1
 * Author:            Local Spam
 * Author URI:        https://github.com/masteritua
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       lean-antispam
 * Domain Path:       /languages
 *
 * @package AntiSpam
 */

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

if ( ! defined( 'ANTISPAM_VERSION' ) ) {
	define( 'ANTISPAM_VERSION', '1.2.0' );
	define( 'ANTISPAM_FILE', __FILE__ );
	define( 'ANTISPAM_DIR', __DIR__ );
	define( 'ANTISPAM_MIN_PHP', '8.1' );
}

/*
 * Composer autoloader only. This file must never contain business logic and must not
 * register hooks at load time — see docs/ARCHITECTURE.md §3 and §9, and the test
 * tests/Unit/PluginHeaderTest.php that enforces it.
 */
if ( is_readable( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}

/*
 * Bootstrap: registers lifecycle hooks and defers runtime hooks to `plugins_loaded`.
 * The entry file stays free of hook calls on purpose (tests/Unit/PluginHeaderTest.php).
 */
if ( class_exists( \AntiSpam\Platform\WordPress\PlatformBootstrap::class ) ) {
	\AntiSpam\Platform\WordPress\PlatformBootstrap::boot();
}
