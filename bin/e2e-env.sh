#!/usr/bin/env bash
# A real WordPress for E2E without Docker: MariaDB + WordPress + PHP's built-in server.
#
# Why: Playwright needs a site, and a machine may have no reachable Docker daemon at all (a sandbox
# that masks /var/run/docker.sock, or a host nobody can give root on). Everything here runs as an
# unprivileged user against a live database — the same plugin code, the same admin screens, the same
# hooks. docs/LOCAL-WP.md is the long-form version of these steps.
#
# Idempotent: each stage checks before it acts, so a second run is a couple of milliseconds.
#
# Usage:
#   bin/e2e-env.sh                 # provision (if needed) and serve on 127.0.0.1:8088 (foreground)
#   bin/e2e-env.sh --setup         # provision only, no server
#   bin/e2e-env.sh --status        # what is up, and where
#   bin/e2e-env.sh --stop          # stop the built-in server
#   bin/e2e-env.sh --port 8090     # another port (also E2E_PORT)
#   E2E_DB_PORT=3311 bin/e2e-env.sh # another database port (default 3307)
#
# Playwright starts this by itself (see playwright.config.ts), so `npm run e2e` is the only command
# a human needs. Admin login for the specs: admin / adminpass123.
set -euo pipefail

root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
prefix="${TMPDIR:-/tmp}/anti-spam-e2e"
wp_dir="$prefix/wordpress"
db_prefix="${TMPDIR:-/tmp}/anti-spam-db"
# A second stand (another worktree, or a leftover server from an earlier session on 3307) only
# needs a different port — the rest of the paths are derived from TMPDIR.
db_port="${E2E_DB_PORT:-3307}"
db_name="wordpress_e2e"
db_user="wp"
db_pass="wppass"
admin_user="${E2E_ADMIN_USER:-admin}"
admin_pass="${E2E_ADMIN_PASS:-adminpass123}"
admin_email="${E2E_ADMIN_EMAIL:-admin@example.test}"
port="${E2E_PORT:-8088}"
action="serve"

while [ $# -gt 0 ]; do
	case "$1" in
		--setup) action="setup"; shift ;;
		--status) action="status"; shift ;;
		--stop) action="stop"; shift ;;
		--port) port="${2:?--port needs a number}"; shift 2 ;;
		--port=*) port="${1#*=}"; shift ;;
		-h | --help)
			awk 'NR == 1 { next } /^set / { exit } { sub(/^# ?/, ""); print }' "${BASH_SOURCE[0]}"
			exit 0
			;;
		*) printf 'unknown option: %s\n' "$1" >&2; exit 2 ;;
	esac
done

fail() { printf 'FAIL %s\n' "$1" >&2; exit 1; }
note() { printf 'OK   %s\n' "$1"; }
url="http://127.0.0.1:$port"
pid_file="$prefix/php-server.pid"
router="$prefix/router.php"
wp_cli="$prefix/wp-cli.phar"

server_up() { curl -sf -o /dev/null -m 2 "$url/wp-login.php"; }

if [ "$action" = "status" ]; then
	if server_up; then note "serving $url"; else printf 'IDLE nothing on %s\n' "$url"; fi
	if [ -f "$wp_dir/wp-config.php" ]; then note "wordpress $wp_dir"; fi
	printf 'admin: %s / %s\n' "$admin_user" "$admin_pass"
	exit 0
fi

if [ "$action" = "stop" ]; then
	if [ -f "$pid_file" ] && kill -0 "$(cat "$pid_file")" 2>/dev/null; then
		kill "$(cat "$pid_file")"
		note "stopped the server on $port"
	fi
	rm -f "$pid_file"
	exit 0
fi

# 1. PHP with mysqli. The repo's toolchain is the fallback when the machine has no `php`, and it is
# addressed by prefix: `command -v php` is empty exactly when the extension is missing, so deriving
# the destination from it unpacks the .deb on top of `/`.
toolchain="${TOOLCHAIN_PREFIX:-${HOME:-/tmp}/.local/share/anti-spam-toolchain}"

if ! command -v php >/dev/null 2>&1 || ! php -m 2>/dev/null | grep -qx mysqli; then
	[ -x "$root_dir/bin/dev-php.sh" ] || fail "no php with mysqli, and bin/dev-php.sh is missing"
	# --print-path only prints; on a machine whose own php lacks mysqli (or has no php at all) the
	# toolchain has to exist first, otherwise the eval leaves the ambient php in place and the
	# mysqli step below unpacks the extension into an ini nobody reads.
	[ -x "$toolchain/php" ] || "$root_dir/bin/dev-php.sh" --prefix "$toolchain" >/dev/null
	eval "$("$root_dir/bin/dev-php.sh" --prefix "$toolchain" --print-path)"
	command -v php >/dev/null 2>&1 || fail "bin/dev-php.sh did not put php on PATH"
	note "php $(php -r 'echo PHP_VERSION;') from $toolchain"
fi

# mysqli is bin/dev-php.sh's job: the toolchain installs it when the package is missing (ADR-068).
php_modules="$(php -m 2>/dev/null || true)"
case "$php_modules" in
	*mysqli*) : ;;
	*)
		"$root_dir/bin/dev-php.sh" >/dev/null || fail "cannot install mysqli into $toolchain"
		php_modules="$(php -m 2>/dev/null || true)"
		case "$php_modules" in
			*mysqli*) note "php mysqli installed into $toolchain" ;;
			*) fail "php still has no mysqli (see docs/LOCAL-WP.md §1)" ;;
		esac
		;;
esac

# 2. Database. bin/dev-db.sh installs MariaDB without root and starts it detached.
[ -x "$root_dir/bin/dev-db.sh" ] || fail "bin/dev-db.sh is missing"
"$root_dir/bin/dev-db.sh" --port "$db_port" >/dev/null || fail "the database did not start"
db_client="$db_prefix/root/usr/bin/mariadb"
db_lib="$db_prefix/root/usr/lib/x86_64-linux-gnu"
[ -x "$db_client" ] || fail "no mariadb client at $db_client"

LD_LIBRARY_PATH="$db_lib" "$db_client" --socket="$db_prefix/mysql.sock" -u root <<SQL || fail "cannot create the test database"
CREATE DATABASE IF NOT EXISTS ${db_name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${db_user}'@'127.0.0.1' IDENTIFIED BY '${db_pass}';
GRANT ALL PRIVILEGES ON ${db_name}.* TO '${db_user}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
note "database ${db_name} on 127.0.0.1:${db_port}"

# 3. WordPress core + WP-CLI, downloaded once into the prefix.
mkdir -p "$prefix"
if [ ! -f "$wp_dir/wp-load.php" ]; then
	curl -sSL -o "$prefix/wp.tar.gz" https://wordpress.org/latest.tar.gz || fail "cannot download WordPress"
	tar xzf "$prefix/wp.tar.gz" -C "$prefix" || fail "cannot unpack WordPress"
	note "wordpress core unpacked into $wp_dir"
fi

if [ ! -f "$wp_cli" ]; then
	curl -sSL -o "$wp_cli" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar || fail "cannot download WP-CLI"
	chmod +x "$wp_cli"
fi

wp() {
	WP_CLI_CACHE_DIR="$prefix/.wp-cli-cache" php "$wp_cli" --path="$wp_dir" --allow-root "$@" 2>&1
}

if [ ! -f "$wp_dir/wp-config.php" ]; then
	wp config create --dbname="$db_name" --dbuser="$db_user" --dbpass="$db_pass" --dbhost="127.0.0.1:$db_port" --skip-check >/dev/null
	wp config set WP_DEBUG true --raw >/dev/null
	wp config set WP_DEBUG_LOG true --raw >/dev/null
	wp config set WP_DEBUG_DISPLAY false --raw >/dev/null
	note "wp-config.php written"
fi

if ! wp core is-installed >/dev/null 2>&1; then
	wp core install \
		--url="$url" \
		--title="AntiSpam E2E" \
		--admin_user="$admin_user" \
		--admin_password="$admin_pass" \
		--admin_email="$admin_email" \
		--skip-email >/dev/null || fail "core install failed"
	note "wordpress installed at $url"
fi

# The install command is not enough: a database that was installed before (or shared with another
# checkout) keeps its old URLs, and a stale siteurl sends the login POST to a path this server does
# not serve — which shows up as "Cookies are blocked" instead of anything useful.
wp option update siteurl "$url" >/dev/null
wp option update home "$url" >/dev/null
home="$(wp option get home 2>/dev/null | tr -d '[:space:]')"
[ "$home" = "$url" ] || fail "home is $home, expected $url"
note "site urls pinned to $url"

# The plugin is symlinked, not copied: the specs then always exercise the working tree.
plugin_link="$wp_dir/wp-content/plugins/lean-antispam"
mkdir -p "$wp_dir/wp-content/plugins"
if [ ! -e "$plugin_link" ]; then
	ln -s "$root_dir" "$plugin_link"
fi

if ! wp plugin is-active lean-antispam >/dev/null 2>&1; then
	wp plugin activate lean-antispam >/dev/null || fail "cannot activate the plugin"
	note "plugin activated"
fi

# The add-on is a separate plugin (ADR-084) and the licence, trial and paid-feature specs live in it,
# so the stand has to have it installed and active the way a paying site does. It is symlinked for the
# same reason as the free plugin: the specs then run against the working tree, not a stale copy.
# The public repository has no `pro/` (ADR-123): the stand then runs the free plugin alone and the
# specs that need the add-on skip themselves (`hasAddon()` in tests/E2E/support.ts).
pro_link="$wp_dir/wp-content/plugins/lean-antispam-pro"
if [ -f "$root_dir/pro/autoload.php" ]; then
	if [ ! -e "$pro_link" ]; then
		ln -s "$root_dir/pro" "$pro_link"
	fi

	if ! wp plugin is-active lean-antispam-pro >/dev/null 2>&1; then
		wp plugin activate lean-antispam-pro >/dev/null || fail "cannot activate the add-on (it requires the free plugin)"
		note "add-on activated"
	fi
fi

# WPForms redirects the first admin page load after activation to its setup wizard, which is not
# the screen any spec asked for. The plugin's own switch for that is the option below; the stand is
# a test site, so the wizard is off before a spec ever navigates.
if wp plugin is-active wpforms-lite >/dev/null 2>&1; then
	wp option update wpforms_activation_redirect 1 >/dev/null 2>&1 || true
fi

# The contact-form spec needs something a visitor can submit: one CF7 form on one page. Seeded
# idempotently (`wp eval-file`) so the stand is the same on the first and the tenth run. A stock
# WordPress has no form plugin, so the stand installs CF7 itself (a CI runner starts from nothing);
# an offline host keeps the failed download non-fatal and the spec skips itself instead.
if ! wp plugin is-active contact-form-7 >/dev/null 2>&1; then
	wp plugin install contact-form-7 --activate >/dev/null 2>&1 \
		|| note "contact-form-7 was not installed (offline?): the contact-form spec will skip"
fi

if wp plugin is-active contact-form-7 >/dev/null 2>&1; then
	wp eval-file "$root_dir/bin/e2e-cf7-seed.php" >/dev/null 2>&1 || true
fi

# The upgrade notice (ADR-238) appears on the settings screen once per release line, and only to a
# site that has already refused submissions or is older than a week. The stand is a fresh install, so
# its age is seeded and any dismissal cleared on every setup — the spec then always meets the block
# once and proves that dismissing it sticks.
wp option update antispam_installed_at 1700000000 >/dev/null 2>&1 || true
wp option delete antispam_upgrade_notice >/dev/null 2>&1 || true

# The state-notice banner (docs/PAID-NOTICES.md) is one-off per state, so a second run of the spec
# would meet a stamped event and see nothing. The stand forgets the stamp on every setup, exactly as
# it forgets the upgrade dismissal above.
wp option delete antispam_license_state_notice >/dev/null 2>&1 || true

# `wp option get` prints its "does it exist?" error on stdout (bin/e2e-env.sh's wp() merges stderr
# into stdout), so ask PHP for the value instead: a missing option must yield an empty string here,
# not an error message that silently satisfies the check below.
schema="$(wp eval 'echo (string) get_option( "antispam_schema_version", "" );' | tr -d '[:space:]' || true)"
[ -n "$schema" ] || fail "antispam_schema_version is empty: the migrations did not run (is vendor/autoload.php present? the activation hook needs it)"
note "schema version $schema"

if [ "$action" = "setup" ]; then
	printf 'ready: %s  (admin %s / %s)\n' "$url" "$admin_user" "$admin_pass"
	exit 0
fi

# 4. Serve. WordPress needs a router for pretty URLs; static files are served directly.
#
# The plugins are symlinks into the working tree (bin/e2e-env.sh), so `realpath()` deliberately leaves
# the WordPress root for their assets — comparing the real path against the root would refuse every
# paid script the add-on enqueues. Path traversal is refused on the lexical path instead: no `..`
# segment ever reaches the guard, and nothing outside the site can be named without one.
cat > "$router" <<'PHP'
<?php
$root = getenv( 'E2E_WP_ROOT' );
$path = (string) parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH );
$path = '/' . ltrim( $path, '/' );
$lexical = $root . $path;
if ( '/' !== $path && ! str_contains( $path, '..' ) && file_exists( $lexical ) ) {
	if ( is_file( $lexical ) ) {
		return false;
	}
	if ( is_file( $lexical . '/index.php' ) ) {
		require $lexical . '/index.php';
		return true;
	}
}
require $root . '/index.php';
return true;
PHP

# A server that answers is reused (Playwright passes reuseExistingServer), but this process must stay
# alive: webServer treats an early exit as a failure even when the site is already up.
if server_up; then
	note "already serving $url"
	while server_up; do
		sleep 5
	done
	note "the other server on $port is gone"
	exit 0
fi

# Something else on the port would surface later as a confusing "Address already in use" from php -S.
if ( exec 3<>"/dev/tcp/127.0.0.1/$port" ) 2>/dev/null; then
	fail "port $port is taken by a process that is not this WordPress (bin/e2e-env.sh --stop, or another --port)"
fi

E2E_WP_ROOT="$wp_dir" php -S "127.0.0.1:$port" -t "$wp_dir" "$router" &
echo $! > "$pid_file"
for _ in $(seq 1 30); do
	if server_up; then
		note "serving $url (admin $admin_user / $admin_pass)"
		wait
		exit 0
	fi
	sleep 1
done

kill "$(cat "$pid_file")" 2>/dev/null || true
rm -f "$pid_file"
fail "the built-in server did not answer on $url"
