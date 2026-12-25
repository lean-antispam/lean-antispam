#!/usr/bin/env bash
# Public-mirror gate (ADR-116 §7.5, ADR-123, docs/REPO-PLAN.md phase 2.1).
#
# The free plugin is published as a fresh tree with no history. This gate is **default-deny**: a tree
# is publishable only when every top-level entry is on the whitelist, and the sensitive directories
# (`bin/`, `bin/lib/`, `docs/`, `datasets/`, `.github/`) are whitelisted entry by entry. A blacklist
# was the wrong shape here — the public tree kept growing agent/IDE/build leftovers (`.reasonix/`,
# `reasonix.toml`, `.idea/`, `test-results/`, `docker-compose.yml`), and "everything not forbidden"
# let them through. The whitelist is `docs/CODE-PROTECTION.md` §7.1 in executable form.
#
# Usage:
#   bin/public-tree-check.sh [ROOT]      # default: this repository root
#
# Exits non-zero and prints one FAIL line per finding; exits 0 with a single OK line otherwise.
# The content scan covers the code a customer installs, the same set `release-check.sh` §5a2 scans:
# `src/`, the plugin entry points, `languages/`, `assets/`, `readme.txt`. Tests may name `AntiSpam\Pro`
# (they skip themselves when the add-on is absent, ADR-119) and `bin/` legitimately mints keys on the
# vendor's own server — neither is a leak.
set -euo pipefail

root="${1:-$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)}"
[ -d "$root" ] || { printf 'FAIL not a directory: %s\n' "$root" >&2; exit 2; }

failures=0
fail() { printf 'FAIL %s\n' "$1"; failures=$(( failures + 1 )); }

# --- whitelists: shared with bin/export-public-tree.sh, so the gate and the builder agree ---------

WHITELIST_LIB="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/lib/public-whitelist.sh"
# shellcheck source=bin/lib/public-whitelist.sh
. "$WHITELIST_LIB"

# Why a known-private path does not belong, so the failure explains itself instead of just "no".
private_reason() {
	case "$1" in
		pro) printf 'pro/ is present — the add-on belongs to the private repository (ADR-123)' ;;
		site) printf 'site/ is present — the payment site ships from the private repository (ADR-123)' ;;
		deploy) printf 'deploy/ is present — server templates stay private (§7.1)' ;;
		bin/issue-license.php|bin/lib/license-mint.php) printf '%s is a private tool (ADR-114/ADR-123)' "$1" ;;
		docs/*) printf '%s is an internal document (§7.1)' "$1" ;;
		bin/*) printf '%s is vendor-side tooling, not part of the free plugin (§7.1)' "$1" ;;
		*) return 1 ;;
	esac
	return 0
}

reject() {
	local reason
	if reason="$(private_reason "$1")"; then
		fail "$reason"
	else
		fail "$1 is not on the public whitelist (§7.1)"
	fi
}

# --- 1. top level: every entry must be whitelisted ------------------------------------------------

while IFS= read -r entry; do
	name="$(basename "$entry")"
	top_allowed "$name" || reject "$name"
done < <(find "$root" -mindepth 1 -maxdepth 1 | sort)

# --- 2. sensitive directories: entry by entry -----------------------------------------------------

check_dir() {
	local dir="$1" predicate="$2" entry name
	[ -d "$root/$dir" ] || return 0
	while IFS= read -r entry; do
		name="$(basename "$entry")"
		"$predicate" "$name" || reject "$dir/$name"
	done < <(find "$root/$dir" -mindepth 1 -maxdepth 1 | sort)
}

check_dir bin bin_allowed
check_dir bin/lib bin_lib_allowed
check_dir docs docs_allowed
check_dir datasets datasets_allowed
check_dir .github github_allowed
check_dir .github/workflows workflow_allowed

# --- 3. nothing hidden or generated hides inside the tree -----------------------------------------

while IFS= read -r entry; do
	if leftover_name "$(basename "$entry")"; then
		fail "${entry#"$root"/} is a dev/build leftover and never ships"
	fi
done < <(find "$root" -mindepth 1 \( -name vendor -o -name node_modules -o -name dist -o -name build \
	-o -name test-results -o -name .idea -o -name .reasonix -o -name __pycache__ -o -name .DS_Store \) \
	-not -path '*/node_modules/*' -prune -print)

# --- 3b. tests of private tooling never ship: the tooling is not in the public tree ----------------

while IFS= read -r test; do
	[ -z "$test" ] || [ ! -e "$root/$test" ] || fail "$test exercises private tooling that is not in the public tree"
done < <(private_tests)

# --- 4. content scan over the code that actually ships --------------------------------------------

shipped=()
for path in src lean-antispam.php uninstall.php languages assets readme.txt; do
	[ -e "$root/$path" ] && shipped+=("$root/$path")
done

if [ "${#shipped[@]}" -gt 0 ]; then
	while IFS= read -r hit; do
		[ -n "$hit" ] && fail "${hit#"$root"/} mentions the paid half or the mint tooling"
	done < <(grep -rIl --exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=dist \
		-E 'AntiSpam\\Pro|ANTISPAM_LICENSE_PRIVATE_KEY|antispam_license_mint' \
		"${shipped[@]}" 2>/dev/null || true)
fi

if [ "$failures" -gt 0 ]; then
	printf '%d finding(s): this tree is not publishable as the public free repo.\n' "$failures" >&2
	exit 1
fi

printf 'OK     public tree is clean (whitelist only: no pro/, no site/, no server tooling, no leftovers) — %s\n' "$root"
