#!/usr/bin/env bash
# One leg of the T12 matrix (docs/TESTING.md T12), run on a workstation or inside CI.
#
# The GitHub job (.github/workflows/matrix.yml) runs the same steps on every PHP/WP/database
# combination. This script exists so a leg can be run locally — it needs only what the repo already
# has: the wp-cli phar, bin/dev-db.sh (MariaDB, no Docker), bin/build-package.sh and
# bin/dev-php.sh. The PHP axis is whatever `php` is on PATH here; CI covers the rest.
#
# Usage:
#   bin/matrix-leg.sh --wp 6.4 --db mariadb      # WordPress 6.4 on MariaDB
#   bin/matrix-leg.sh --wp latest --db sqlite    # WordPress latest on the SQLite drop-in
#   bin/matrix-leg.sh --wp 6.5 --db mariadb --php 8.3
#
# What it proves, and why it is not the unit suite: the *packaged* plugin (vendor/psr inside the
# zip, no composer after unpacking) activates on a WordPress it did not ship with, the smoke script
# (docs/examples/wp-smoke.php) passes, and `debug.log` stays empty — on PHP 8.4 that last check is
# the deprecation gate as much as the functional one.
set -euo pipefail

root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
wp_version="latest"
db_kind="mariadb"
php_want=""

while [ $# -gt 0 ]; do
	case "$1" in
		--wp) wp_version="$2"; shift 2 ;;
		--wp=*) wp_version="${1#*=}"; shift ;;
		--db) db_kind="$2"; shift 2 ;;
		--db=*) db_kind="${1#*=}"; shift ;;
		--php) php_want="$2"; shift 2 ;;
		--php=*) php_want="${1#*=}"; shift ;;
		-h | --help)
			awk 'NR == 1 { next } /^set / { exit } { sub(/^# ?/, ""); print }' "${BASH_SOURCE[0]}"
			exit 0
			;;
		*) printf 'FAIL unknown argument %s\n' "$1" >&2; exit 1 ;;
	esac
done

case "$db_kind" in
	mariadb | sqlite) ;;
	*) printf 'FAIL --db must be mariadb or sqlite (the MySQL 8.0 leg runs in CI: no MySQL server here)\n' >&2; exit 1 ;;
esac

fail() { printf 'FAIL %s\n' "$1" >&2; exit 1; }
note() { printf 'OK   %s\n' "$1"; }

prefix="${TMPDIR:-/tmp}/anti-spam-matrix"
leg="$prefix/wp-${wp_version}-${db_kind}"
wp_path="$leg/wp"
sqlite_prefix="${TMPDIR:-/tmp}/anti-spam-sqlite"
db_prefix="${TMPDIR:-/tmp}/anti-spam-db"
wp_cli="${WORDPRESS_CLI:-${prefix}/wp-cli.phar}"
db_name="matrix_${wp_version//./_}_${db_kind}"
db_name="${db_name//-/_}"
db_user="matrix"
db_pass="matrixpass"

if [ -n "$php_want" ]; then
	current="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null || true)"
	if [ "$current" != "$php_want" ]; then
		fail "this box runs PHP ${current:-unknown}, the leg asked for ${php_want}: the PHP axis is CI-only (shivammathur/setup-php)"
	fi
fi

note "leg: wp ${wp_version} on ${db_kind} (php $(php -r 'echo PHP_VERSION;'))"

# 1. The package, built once and reused by every leg.
dist="$prefix/dist"
# Built from the working tree, not HEAD: a leg is usually run to measure a change before it is
# committed (CI builds the committed tree, which is a clean checkout anyway).
"$root_dir/bin/build-package.sh" --out "$dist" --worktree >/dev/null || fail "cannot build the package"
zip_file="$(ls "$dist"/lean-antispam-*.zip | head -1)"
note "package $(basename "$zip_file")"

# 2. wp-cli.
if [ ! -f "$wp_cli" ]; then
	[ -f "${TMPDIR:-/tmp}/anti-spam-e2e/wp-cli.phar" ] && wp_cli="${TMPDIR:-/tmp}/anti-spam-e2e/wp-cli.phar"
fi
if [ ! -f "$wp_cli" ]; then
	mkdir -p "$(dirname "$wp_cli")"
	curl -sSL -o "$wp_cli" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar || fail "cannot download WP-CLI"
fi
wp() {
	WP_CLI_CACHE_DIR="${prefix}/.wp-cli-cache" php "$wp_cli" --path="$wp_path" --allow-root "$@" 2>&1
}

# 3. A clean site for this leg.
rm -rf "$wp_path"
mkdir -p "$wp_path"

if [ "$db_kind" = "mariadb" ]; then
	"$root_dir/bin/dev-db.sh" --port 3307 >/dev/null || fail "MariaDB did not start"
	db_client="$db_prefix/root/usr/bin/mariadb"
	db_lib="$db_prefix/root/usr/lib/x86_64-linux-gnu"
	[ -x "$db_client" ] || fail "no mariadb client at $db_client"
	LD_LIBRARY_PATH="$db_lib" "$db_client" --no-defaults --socket="$db_prefix/mysql.sock" -u root <<SQL || fail "cannot create the leg database"
DROP DATABASE IF EXISTS ${db_name};
CREATE DATABASE ${db_name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${db_user}'@'127.0.0.1' IDENTIFIED BY '${db_pass}';
GRANT ALL PRIVILEGES ON ${db_name}.* TO '${db_user}'@'127.0.0.1';
FLUSH PRIVILEGES;
SQL
	db_host="127.0.0.1:3307"
else
	rm -rf "$sqlite_prefix"
	mkdir -p "$sqlite_prefix"
	db_host="localhost"
fi

# 4. WordPress of the version under test. Downloaded as a tarball and unpacked with `tar` on purpose:
# `wp core download` needs PHP's zip extension, which the hermetic toolchain here does not carry —
# and the CI runner does not need to be the only place where the matrix can run.
if [ "$wp_version" = "latest" ]; then
	want="latest"
else
	want="$wp_version"
fi
( cd "$wp_path" && curl -sSL -o wp.tar.gz "https://wordpress.org/wordpress-${want}.tar.gz" && tar -xzf wp.tar.gz --strip-components=1 && rm wp.tar.gz ) || fail "cannot download WordPress ${want}"
note "core $(wp core version | tr -d '[:space:]')"

if [ "$db_kind" = "sqlite" ]; then
	# The drop-in needs pdo_sqlite. bin/dev-php.sh installs it like mysqli; a PHP from somewhere else
	# may not have it, so say so rather than failing later with WordPress's own message.
	php -m > "$leg/modules.txt" 2>/dev/null || true
	grep -qix 'pdo_sqlite' "$leg/modules.txt" || fail "this PHP has no pdo_sqlite (run bin/dev-php.sh, or install php-sqlite3)"

	# The official drop-in: a SQLite file instead of a database server.
	curl -sSL -o "$leg/sqlite.zip" https://downloads.wordpress.org/plugin/sqlite-database-integration.latest-stable.zip || fail "cannot download the SQLite drop-in"
	unzip -q -o "$leg/sqlite.zip" -d "$wp_path/wp-content/plugins" || fail "cannot unpack the SQLite drop-in"
	cp "$wp_path/wp-content/plugins/sqlite-database-integration/db.copy" "$wp_path/wp-content/db.php"
	sed -i "s#{SQLITE_IMPLEMENTATION_FOLDER_PATH}#$wp_path/wp-content/plugins/sqlite-database-integration#g" "$wp_path/wp-content/db.php"
	sed -i "s#{SQLITE_PLUGIN}#sqlite-database-integration/load.php#g" "$wp_path/wp-content/db.php"
fi

wp config create --dbname="$db_name" --dbuser="$db_user" --dbpass="$db_pass" --dbhost="$db_host" --skip-check >/dev/null || fail "cannot write wp-config.php"

# The drop-in keeps its database file where DB_DIR points; without it every leg would share the core.
if [ "$db_kind" = "sqlite" ]; then
	wp config set DB_DIR "$sqlite_prefix" >/dev/null || fail "cannot point SQLite at $sqlite_prefix"
fi
wp config set WP_DEBUG true --raw >/dev/null
wp config set WP_DEBUG_LOG true --raw >/dev/null
wp config set WP_DEBUG_DISPLAY false --raw >/dev/null
install_out="$(wp core install --url="http://localhost:8080" --title="T12" --admin_user=admin --admin_password=password --admin_email=t12@example.test --skip-email 2>&1 || true)"
grep -qi "^Success" <<<"$install_out" || { printf "%s\n" "$install_out" >&2; fail "cannot install WordPress"; }

# 5. The packaged plugin, unpacked the way a site owner unzips it. The archive carries its own
# `lean-antispam/` directory (ADR-163), so the target is `plugins/`, not `plugins/lean-antispam`:
# unzipping into the latter nested a second `lean-antispam/` and every leg failed the vendor check.
unzip -q "$zip_file" -d "$wp_path/wp-content/plugins" || fail "cannot unzip the package"
[ -f "$wp_path/wp-content/plugins/lean-antispam/vendor/autoload.php" ] || fail "the package has no vendor/autoload.php"
[ -f "$wp_path/wp-content/plugins/lean-antispam/composer.json" ] || fail "the package lost composer.json (Plugin Check wants it next to vendor/, ADR-041)"
[ ! -e "$wp_path/wp-content/plugins/lean-antispam/composer.lock" ] || fail "the package still ships composer.lock"

wp plugin activate lean-antispam >/dev/null || fail "cannot activate the plugin"
wp plugin list --status=active --field=name | grep -qx lean-antispam || fail "the plugin is not active"

# 6. The smoke script the matrix exists to run.
wp eval-file "$root_dir/docs/examples/wp-smoke.php" >/dev/null || fail "the smoke script failed"
note "smoke passed"

# 7. No PHP diagnostics — on PHP 8.4 this is the deprecation gate.
log="$wp_path/wp-content/debug.log"
if [ -f "$log" ] && [ -s "$log" ]; then
	printf 'PHP diagnostics written during the run:\n' >&2
	head -40 "$log" >&2
	fail "debug.log is not empty"
fi
note "debug.log clean"
note "leg green: wp ${wp_version} on ${db_kind}"
