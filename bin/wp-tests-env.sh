#!/usr/bin/env bash
# Integration tests (T6) against a **real** WordPress and a **real** MySQL — no Docker, no root.
#
# Why: T6 exists to prove what the unit suite cannot. `dbDelta()` only does anything inside a real
# WP, `$wpdb->prepare()` and `INSERT … ON DUPLICATE KEY UPDATE` only behave as documented on a real
# server, and uninstall "leaves no traces" is a question about actual tables and option rows. The
# wp-env path needs a Docker daemon; this one reuses what the repo already has — bin/dev-php.sh,
# bin/dev-db.sh and the WordPress core that bin/e2e-env.sh downloads — plus the official WP test
# library from wordpress-develop, pinned to the core version in the stand.
#
# Usage:
#   bin/wp-tests-env.sh --setup            # provision library + config + test database
#   bin/wp-tests-env.sh --run              # setup, then `phpunit --testsuite=integration`
#   bin/wp-tests-env.sh --run -- --filter FooTest
#   bin/wp-tests-env.sh --run --multisite  # the same suite on a network (own database)
#   bin/wp-tests-env.sh --status
#
# Playwright is not involved: this is PHPUnit with WP_UnitTestCase.
set -euo pipefail

root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
prefix="${TMPDIR:-/tmp}/anti-spam-wp-tests"
e2e_prefix="${TMPDIR:-/tmp}/anti-spam-e2e"
toolchain="${TOOLCHAIN_PREFIX:-${HOME:-/tmp}/.local/share/anti-spam-toolchain}"
db_prefix="${TMPDIR:-/tmp}/anti-spam-db"
wp_core="${WP_CORE_DIR:-$e2e_prefix/wordpress}"
develop_repo="https://github.com/WordPress/wordpress-develop.git"

db_host="127.0.0.1:3307"
db_user="wp"
db_pass="wppass"

action="setup"
multisite=0

while [ $# -gt 0 ]; do
	case "$1" in
		--setup) action="setup"; shift ;;
		--run) action="run"; shift ;;
		--multisite) multisite=1; shift ;;
		--status) action="status"; shift ;;
		--) shift; break ;;
		-h | --help)
			awk 'NR == 1 { next } /^set / { exit } { sub(/^# ?/, ""); print }' "${BASH_SOURCE[0]}"
			exit 0
			;;
		*) break ;;
	esac
done

# A network install creates extra tables (wptests_blogs, wptests_site, …). Mixing the two modes in
# one schema leaves a database that is half single, half network, so each mode gets its own.
if [ "$multisite" = 1 ]; then
	db_name="${WP_TESTS_DB_NAME:-wordpress_tests_ms}"
else
	db_name="${WP_TESTS_DB_NAME:-wordpress_tests}"
fi

fail() { printf 'FAIL %s\n' "$1" >&2; exit 1; }
note() { printf 'OK   %s\n' "$1"; }

if [ "$action" = "status" ]; then
	if [ -f "$prefix/tests/phpunit/includes/bootstrap.php" ]; then
		note "wp test library $prefix/tests/phpunit"
	fi
	if [ -f "$prefix/wp-tests-config.php" ]; then
		note "config $prefix/wp-tests-config.php (db $db_name)"
	fi
	if [ -d "$wp_core/wp-includes" ]; then
		note "wordpress core $wp_core"
	fi
	exit 0
fi

# 1. PHP. The toolchain is hermetic (own php.ini + php wrapper), so composer's `phpunit` entry point
# and the WP test library's `WP_PHP_BINARY` subprocess both find the same interpreter.
# CI sets `ANTISPAM_PHP_BIN` to the PHP its setup-php action already installed: bin/dev-php.sh
# downloads distro packages that a runner's newer apt mirror no longer carries (php8.3-cli → 404),
# and the interpreter on PATH is the same one either way.
if [ -n "${ANTISPAM_PHP_BIN:-}" ]; then
	[ -x "$ANTISPAM_PHP_BIN" ] || fail "ANTISPAM_PHP_BIN is not executable: $ANTISPAM_PHP_BIN"
else
	if [ ! -x "$toolchain/php" ]; then
		"$root_dir/bin/dev-php.sh" >/dev/null || fail "cannot install the PHP toolchain"
	fi
	export PATH="$toolchain:$PATH"
	export PHPRC="$toolchain"
	export PHP_INI_SCAN_DIR=""
fi
php -m >/dev/null 2>&1 || fail "the php wrapper does not run"
# Not `php -m | grep -q`: grep exits at the first match, php dies of SIGPIPE, and `pipefail` turns a
# successful check into a 141. That cost a round here and on CI before (ADR-052).
php_modules="$(php -m 2>/dev/null || true)"
case "$(printf '%s\n' "$php_modules" | tr '[:upper:]' '[:lower:]')" in
	*mysqli*) : ;;
	*)
		# An existing toolchain may predate the mysqli package: bin/dev-php.sh installs it, and it is
		# the toolchain's own job, not the caller's (the CI integration leg hit exactly this).
		[ -n "${ANTISPAM_PHP_BIN:-}" ] || "$root_dir/bin/dev-php.sh" >/dev/null || fail "cannot install mysqli into $toolchain"
		php_modules="$(php -m 2>/dev/null || true)"
		case "$(printf '%s\n' "$php_modules" | tr '[:upper:]' '[:lower:]')" in
			*mysqli*) : ;;
			*) fail "php has no mysqli (see docs/LOCAL-WP.md §1)" ;;
		esac
		;;
esac

# 2. Database. `wordpress_tests` is a separate schema from the E2E stand's, and the WP test suite
# owns only the `wptests_` prefix inside it, so neither run can truncate the other's tables.
"$root_dir/bin/dev-db.sh" --port 3307 >/dev/null || fail "the database did not start"
db_client="$db_prefix/root/usr/bin/mariadb"
db_lib="$db_prefix/root/usr/lib/x86_64-linux-gnu"
[ -x "$db_client" ] || fail "no mariadb client at $db_client"

LD_LIBRARY_PATH="$db_lib" "$db_client" --no-defaults --socket="$db_prefix/mysql.sock" -u root <<SQL || fail "cannot create the test database"
CREATE DATABASE IF NOT EXISTS ${db_name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${db_user}'@'127.0.0.1' IDENTIFIED BY '${db_pass}';
GRANT ALL PRIVILEGES ON ${db_name}.* TO '${db_user}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
note "database $db_name on 127.0.0.1:3307 ($([ "$multisite" = 1 ] && echo multisite || echo single site))"

# 3. WordPress core. One download for the whole repo: the E2E stand already has it, and testing the
# same core the smoke spec drives means a failure here and a failure there are about the same code.
if [ ! -d "$wp_core/wp-includes" ]; then
	"$root_dir/bin/e2e-env.sh" --setup >/dev/null || fail "cannot provision WordPress (bin/e2e-env.sh --setup)"
fi
[ -f "$wp_core/wp-includes/version.php" ] || fail "no WordPress core at $wp_core"
# awk exits on the first match instead of feeding a `head -1`, so no SIGPIPE under pipefail.
core_version="$(awk -F"'" '/^\$wp_version = /{ print $2; exit }' "$wp_core/wp-includes/version.php")"
[ -n "$core_version" ] || fail "cannot read \$wp_version from $wp_core"
note "wordpress core $core_version at $wp_core"

# 4. Test library. The WP test suite must match the core it boots: `7.2` is not a tag, `7.2.0` is,
# and a trunk library against a released core reports failures that are not the plugin's.
lib_dir="$prefix/tests/phpunit"
if [ ! -f "$lib_dir/includes/bootstrap.php" ]; then
	mkdir -p "$prefix"
	rm -rf "$prefix/repo"
	tag=""
	for candidate in "$core_version" "$core_version.0"; do
		if git ls-remote --exit-code --tags "$develop_repo" "refs/tags/$candidate" >/dev/null 2>&1; then
			tag="$candidate"
			break
		fi
	done
	[ -n "$tag" ] || fail "no wordpress-develop tag matches core $core_version"
	# A blobless sparse clone fetches the two directories the library needs (~34 MB), not the
	# whole develop tree (~65 MB and the whole point of doing this without a daemon).
	git clone --quiet --depth 1 --filter=blob:none --sparse --branch "$tag" -c advice.detachedHead=false "$develop_repo" "$prefix/repo" \
		|| fail "cannot clone wordpress-develop $tag"
	git -C "$prefix/repo" sparse-checkout set tests/phpunit/includes tests/phpunit/data >/dev/null \
		|| fail "cannot narrow the checkout to the test library"
	mkdir -p "$prefix/tests"
	mv "$prefix/repo/tests/phpunit" "$lib_dir" || fail "cannot move the test library into $lib_dir"
	rm -rf "$prefix/repo"
	note "wp test library $tag unpacked into $lib_dir"
fi

# 5. PHPUnit Polyfills. The WP test library refuses to boot without them. They are fetched into the
# prefix instead of composer.json on purpose: this repo keeps runtime dependencies at PSR contracts,
# and a test-only library that WordPress itself ships with is not worth a lock-file entry.
polyfills_version="3.1.2"
if [ ! -f "$prefix/polyfills/phpunitpolyfills-autoload.php" ]; then
	mkdir -p "$prefix/polyfills"
	curl -sSL -o "$prefix/polyfills.tar.gz" \
		"https://codeload.github.com/Yoast/PHPUnit-Polyfills/tar.gz/refs/tags/$polyfills_version" \
		|| fail "cannot download PHPUnit Polyfills $polyfills_version"
	tar xzf "$prefix/polyfills.tar.gz" -C "$prefix/polyfills" --strip-components=1 \
		|| fail "cannot unpack PHPUnit Polyfills"
	rm -f "$prefix/polyfills.tar.gz"
	note "phpunit polyfills $polyfills_version unpacked into $prefix/polyfills"
fi

# 6. Config. Regenerated every time: it encodes paths and the database, and a stale one is the kind
# of failure that reads like a plugin bug.
cat > "$prefix/wp-tests-config.php" <<CONFIG
<?php
/**
 * wp-tests-config.php — generated by bin/wp-tests-env.sh, do not edit.
 *
 * ABSPATH points at the same WordPress core the E2E stand serves, so T6 and T7 fail for the same
 * reasons. The prefix differs from the stand's on purpose: nothing here can touch its data.
 *
 * @package AntiSpam\Tests
 */

define( 'ABSPATH', '${wp_core}/' );
define( 'WP_DEFAULT_THEME', 'default' );

define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', '${prefix}/polyfills' );

define( 'WP_TESTS_DOMAIN', 'example.org' );
define( 'WP_TESTS_EMAIL', 'admin@example.org' );
define( 'WP_TESTS_TITLE', 'Lean Anti-Spam Test Blog' );

define( 'WP_PHP_BINARY', 'php' );

define( 'WP_DEBUG', true );
// T6.21 counts the queries a submission costs; without this the query log stays empty.
define( 'SAVEQUERIES', true );
define( 'WP_DEBUG_LOG', false );
define( 'WP_DEBUG_DISPLAY', false );

define( 'DB_NAME', '${db_name}' );
define( 'DB_USER', '${db_user}' );
define( 'DB_PASSWORD', '${db_pass}' );
define( 'DB_HOST', '${db_host}' );
define( 'DB_CHARSET', 'utf8mb4' );
define( 'DB_COLLATE', '' );

define( 'AUTH_KEY', 'antispam-tests-auth-key' );
define( 'SECURE_AUTH_KEY', 'antispam-tests-secure-auth-key' );
define( 'LOGGED_IN_KEY', 'antispam-tests-logged-in-key' );
define( 'NONCE_KEY', 'antispam-tests-nonce-key' );
define( 'AUTH_SALT', 'antispam-tests-auth-salt' );
define( 'SECURE_AUTH_SALT', 'antispam-tests-secure-auth-salt' );
define( 'LOGGED_IN_SALT', 'antispam-tests-logged-in-salt' );
define( 'NONCE_SALT', 'antispam-tests-nonce-salt' );

\$table_prefix = 'wptests_';
CONFIG
note "config $prefix/wp-tests-config.php"

export WP_TESTS_DIR="$lib_dir"
export WP_TESTS_CONFIG_FILE_PATH="$prefix/wp-tests-config.php"
export WP_CORE_DIR="$wp_core"

# The library reads this before installing: `1` installs a network and makes WP_UnitTestCase a
# multisite test case, which is the only difference between the two runs of the same suite.
if [ "$multisite" = 1 ]; then
	export WP_MULTISITE=1
fi

if [ "$action" = "setup" ]; then
	note "ready: run bin/wp-tests-env.sh --run"
	exit 0
fi

cd "$root_dir"
exec php vendor/bin/phpunit --testsuite=integration "$@"
