#!/usr/bin/env bash
# Installs a MariaDB server **without root** and starts it on a non-privileged port.
#
# Why: this workspace has no sudo and no Docker daemon, but the persistence layer needs a real
# database. MariaDB's server core runs happily as an unprivileged user with its own datadir.
#
# Usage:
#   bin/dev-db.sh                 # install + start into ${TMPDIR:-/tmp}/anti-spam-db
#   bin/dev-db.sh --prefix DIR    # custom location
#   bin/dev-db.sh --status        # is it running?
#   bin/dev-db.sh --stop
#   bin/dev-db.sh --socket        # print the socket path (for `mysql --socket=...`)
#
# Then (see docs/LOCAL-WP.md):
#   mariadb --socket=<socket> -u root -e "CREATE DATABASE wordpress_test ..."
set -euo pipefail

prefix="${TMPDIR:-/tmp}/anti-spam-db"
php_lib="/tmp/toolchain/root/usr/lib/x86_64-linux-gnu"
port="3307"
action="install"

while [ $# -gt 0 ]; do
  case "$1" in
    --prefix) prefix="$2"; shift 2 ;;
    --prefix=*) prefix="${1#*=}"; shift ;;
    --port) port="$2"; shift 2 ;;
    --status) action="status"; shift ;;
    --stop) action="stop"; shift ;;
    --socket) action="socket"; shift ;;
    -h|--help) sed -n '2,20p' "$0"; exit 0 ;;
    *) printf 'unknown argument: %s\n' "$1" >&2; exit 2 ;;
  esac
done

socket="$prefix/mysql.sock"
pid="$prefix/mysqld.pid"
db_lib="$prefix/root/usr/lib/x86_64-linux-gnu"
db_client="$prefix/root/usr/bin/mariadb"

# A socket file outlives the server that created it (kill -9, a crashed container, a rebooted
# session), and mariadbd then refuses to start on the port while this script happily reports
# "already running". Ask the server, never the filesystem.
is_running() {
  [ -S "$socket" ] || return 1
  LD_LIBRARY_PATH="$db_lib" "$db_client" --socket="$socket" -u root -e 'SELECT 1' >/dev/null 2>&1
}

# A server can own the port while its socket file is gone: a wiped /tmp, a rebooted container, a
# previous run that died hard. Then `is_running` is false, the cleanup below deletes a pid file that
# was the only handle on the live server, and the new mariadbd dies on "Address already in use" —
# which reaches the caller as "the database did not start", with nothing said about why. Ask the
# port itself, the same way `is_running` asks the server instead of the filesystem.
port_answers() {
  LD_LIBRARY_PATH="$db_lib" "$db_client" -h 127.0.0.1 -P "$port" -u root -e 'SELECT 1' >/dev/null 2>&1
}

case "$action" in
  socket) printf '%s\n' "$socket"; exit 0 ;;
  status)
    if is_running; then
      printf 'running on port %s (socket %s)\n' "$port" "$socket"
      exit 0
    fi
    printf 'not running\n'; exit 1 ;;
  stop)
    if [ -f "$pid" ]; then kill "$(cat "$pid")" 2>/dev/null || true; sleep 2; fi
    printf 'stopped\n'; exit 0 ;;
esac

need() { command -v "$1" >/dev/null 2>&1 || { printf 'missing host tool: %s\n' "$1" >&2; exit 1; }; }
need apt-get
need dpkg-deb

mkdir -p "$prefix/debs" "$prefix/root" "$prefix/data"

if [ ! -x "$prefix/root/usr/sbin/mariadbd" ]; then
  printf '==> downloading MariaDB core packages (no root)\n'
  (
    cd "$prefix/debs"
    apt-get download mariadb-server-core mariadb-client-core liburing2
    for deb in ./*.deb; do dpkg-deb -x "$deb" "$prefix/root"; done
  )
fi

cat > "$prefix/my.cnf" <<INI
[mysqld]
basedir=$prefix/root/usr
datadir=$prefix/data
socket=$socket
pid-file=$pid
port=$port
bind-address=127.0.0.1
skip-log-bin
performance_schema=OFF
innodb_buffer_pool_size=64M
innodb_flush_method=fsync
skip-name-resolve
INI

if [ ! -d "$prefix/data/mysql" ]; then
  printf '==> initialising datadir\n'
  ( cd "$prefix/root/usr" && LD_LIBRARY_PATH="$prefix/root/usr/lib/x86_64-linux-gnu" \
      ./bin/mariadb-install-db --no-defaults --datadir="$prefix/data" --basedir="$prefix/root/usr" \
      --user="$(id -un)" --auth-root-authentication-method=normal --skip-test-db >/dev/null )
fi

if is_running; then
  printf 'already running (socket %s)\n' "$socket"
elif port_answers; then
  printf 'error: 127.0.0.1:%s is already taken by a MariaDB that has no socket at %s\n' "$port" "$socket" >&2
  printf 'stop that server (pid %s) and run this script again: it cannot be reused without its socket\n' \
    "$(cat "$pid" 2>/dev/null || printf 'unknown, see pgrep -a mariadbd')" >&2
  exit 1
else
  # Leftovers from a server that died hard: mariadbd will not bind while they are in the way.
  rm -f "$socket" "$pid"
  printf '==> starting mariadbd on 127.0.0.1:%s\n' "$port"
  LD_LIBRARY_PATH="$db_lib" nohup "$prefix/root/usr/sbin/mariadbd" \
    --defaults-file="$prefix/my.cnf" > "$prefix/error.log" 2>&1 &
  for _ in $(seq 1 30); do
    is_running && break
    sleep 1
  done
fi

LD_LIBRARY_PATH="$db_lib" "$db_client" \
  --socket="$socket" -u root -e "SELECT VERSION() AS version, @@port AS port;"

printf '\nclient: LD_LIBRARY_PATH=%s %s --socket=%s -u root\n' \
  "$php_lib" "$prefix/root/usr/bin/mariadb" "$socket"
