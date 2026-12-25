#!/usr/bin/env bash
# Host-side Docker bootstrap: install if missing, enable the daemon, verify it really runs containers.
#
# Why: E2E (Playwright + axe) and the T12 matrix need a Docker daemon, and docker-compose.yml is the
# supported way to get a real WordPress. A sandbox with a read-only root filesystem and read-only
# cgroups cannot host a daemon at all (docs/LOCAL-WP.md is the no-Docker path) — this script is for
# the host, and it is safe to re-run: every step checks before it acts.
#
# Any user of the checkout can run it; the caller, the checkout's owner and every --user login are
# added to the `docker` group so the next person does not need sudo for `docker compose`.
#
# Usage:
#   bin/dev-docker.sh                 # install/enable + grant the caller and the checkout owner
#   bin/dev-docker.sh --user bob      # also grant socket access to other logins
#   bin/dev-docker.sh --status        # read-only: is the daemon usable, is compose there?
#   bin/dev-docker.sh --no-smoke      # skip the `hello-world` run (which pulls one small image)
#
# Then:  docker compose up -d && docker compose run --rm cli     # WordPress on http://localhost:8088
set -euo pipefail

root_dir="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
original_args=("$@")

grant_users=()
smoke=1
action="install"

usage() {
	awk 'NR == 1 { next } /^set / { exit } { sub(/^# ?/, ""); print }' "${BASH_SOURCE[0]}"
}

while [ $# -gt 0 ]; do
	case "$1" in
		--user) grant_users+=("${2:?--user needs a login}"); shift 2 ;;
		--user=*) grant_users+=("${1#*=}"); shift ;;
		--status) action="status"; shift ;;
		--no-smoke) smoke=0; shift ;;
		-h | --help) usage; exit 0 ;;
		*) printf 'unknown option: %s\n' "$1" >&2; exit 2 ;;
	esac
done

fail() { printf 'FAIL %s\n' "$1" >&2; exit 1; }
note() { printf 'OK   %s\n' "$1"; }

daemon_up() { docker info >/dev/null 2>&1; }

# The one thing that cannot be fixed from inside: a stub socket, or a filesystem without a daemon.
socket_ready() {
	[ -S /var/run/docker.sock ] || fail "no unix socket at /var/run/docker.sock (a char device there means the host is hiding the daemon)"
}

if [ "$action" = "status" ]; then
	socket_ready
	daemon_up || fail "the socket exists but the daemon does not answer"
	note "daemon $(docker info --format '{{.ServerVersion}}')"
	if docker compose version >/dev/null 2>&1; then
		note "compose $(docker compose version --short 2>/dev/null || echo present)"
	else
		printf 'SKIP compose plugin missing\n' >&2
		exit 1
	fi
	exit 0
fi

# Everything below changes the host, so it needs root; re-exec keeps "any user can bring it up" true.
if [ "$(id -u)" -ne 0 ]; then
	command -v sudo >/dev/null 2>&1 || fail "root is required and sudo is not installed"
	exec sudo -- "${root_dir}/bin/dev-docker.sh" "${original_args[@]}"
fi

installed_pkg() { dpkg-query -W -f='${Status}' "$1" 2>/dev/null | grep -q 'install ok installed'; }

# Two package families provide the same CLI and cannot coexist: Docker's own (containerd.io) and
# Ubuntu's (containerd). Asking for the wrong one makes apt give up with "containerd.io Conflicts:
# containerd" on a machine that was working. Order: what is already here, then what the repos offer.
if installed_pkg docker-ce || installed_pkg containerd.io; then
	packages=(docker-ce docker-ce-cli containerd.io docker-compose-plugin)
family="Docker CE"
elif installed_pkg docker.io; then
	packages=(docker.io docker-compose-v2)
family="Ubuntu docker.io"
elif apt-cache policy docker-ce 2>/dev/null | grep -qE 'Candidate: [0-9]'; then
	packages=(docker-ce docker-ce-cli containerd.io docker-compose-plugin)
family="Docker CE"
else
	packages=(docker.io docker-compose-v2)
family="Ubuntu docker.io"
fi

packages+=(acl)

missing=()
for package in "${packages[@]}"; do
	if ! installed_pkg "$package"; then
		missing+=("$package")
	fi
done

if [ "${#missing[@]}" -gt 0 ]; then
	command -v apt-get >/dev/null 2>&1 || fail "no apt-get here; install ${missing[*]} by hand and re-run"
	export DEBIAN_FRONTEND=noninteractive
	apt-get update -qq
	apt-get install -y -q "${missing[@]}"
	note "installed ${missing[*]} (${family})"
else
	note "docker packages already installed (${family})"
fi

if command -v systemctl >/dev/null 2>&1 && [ -d /run/systemd/system ]; then
	systemctl enable --now docker
else
	service docker start >/dev/null 2>&1 || fail "cannot start the daemon: no systemd and no service script"
fi

for _ in $(seq 1 30); do
	daemon_up && break
	sleep 1
done

daemon_up || fail "the daemon did not answer within 30 s (see: journalctl -u docker)"
socket_ready
note "daemon $(docker info --format '{{.ServerVersion}}')"

if docker compose version >/dev/null 2>&1; then
	note "compose $(docker compose version --short 2>/dev/null || echo present)"
else
	fail "the compose plugin is missing from this Docker build"
fi

# Socket access for the people who will use this checkout, not just for whoever ran this script.
candidates=("${grant_users[@]}")
if [ -n "${SUDO_USER:-}" ]; then
	candidates+=("$SUDO_USER")
fi
candidates+=("$(stat -c '%U' "$root_dir")")

getent group docker >/dev/null 2>&1 || groupadd docker

granted=()

for login in "${candidates[@]}"; do
	[ "$login" = "root" ] && continue
	[ "$login" = "UNKNOWN" ] && continue
	if ! id -u "$login" >/dev/null 2>&1; then
		printf 'SKIP no such login: %s\n' "$login" >&2
		continue
	fi
	if id -nG "$login" | tr ' ' '\n' | grep -qx docker; then
		note "$login already in the docker group"
	else
		usermod -aG docker "$login"
		note "$login added to the docker group"
	fi
	granted+=("$login")
done

# A shell that is already open cannot pick up a new supplementary group, and this repo is driven from
# such shells (agents, long-lived terminals). An ACL on the socket works immediately; it is reset when
# the daemon restarts, so re-running this script restores it.
if command -v setfacl >/dev/null 2>&1; then
	acl_count=0
	for login in "${granted[@]}"; do
		if setfacl -m "u:${login}:rw" /var/run/docker.sock 2>/dev/null; then
			acl_count=$(( acl_count + 1 ))
		fi
	done
	if [ "$acl_count" -gt 0 ]; then
		note "socket ACL for ${acl_count} login(s) (works in open shells, not across a daemon restart)"
	fi
else
	printf 'SKIP setfacl missing: open shells need "newgrp docker" or a re-login\n' >&2
fi

if [ "$smoke" -eq 1 ]; then
	# Installing and starting are not the same as *running* a container: this catches a dead
	# runtime (cgroups, storage driver) before a Playwright run discovers it.
	docker run --rm --pull=missing hello-world >/dev/null 2>&1 || fail "the daemon runs but a container did not start (check storage driver and cgroups)"
	note "hello-world ran"
fi

printf '\nnext: docker compose up -d && docker compose run --rm cli   # http://localhost:8088\n'
printf 'note: the docker group applies to new sessions — re-login, or run "newgrp docker" first\n'
