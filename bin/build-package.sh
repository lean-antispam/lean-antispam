#!/usr/bin/env bash
# Builds the shippable plugin archives: `git archive` (no dev files) + runtime vendor deps only.
# Runtime dependencies are PSR interfaces (MIT), so vendor/psr ships inside the plugin.
#
# Usage: bin/build-package.sh [--out DIR] [--tar] [--edition=free|pro] [--pro-dir DIR] [--licence-key FILE]
#                            [--dataset-base-url=URL]
#   `free` (default) is the WordPress.org artifact: `pro/` is removed from the work tree, so the
#   archive carries no paid row, no licence field and nothing a reviewer could call a locked feature
#   (Guideline 5, L1 in docs/CODE-PROTECTION.md, ADR-084). `--edition=org` is accepted as the old
#   name of the same build.
#   `--worktree` builds from the working tree instead of `HEAD` (matrix legs before a commit).
#   `pro` builds the add-on package `lean-antispam-pro` from `pro/` — its own plugin, sold outside the
#   directory, with no composer dependencies of its own: plan rows, licence, and the paid features that
#   have already moved there (ADR-084, ADR-085). `--pro-dir` points at an add-on source outside this
#   repository, so the paid half can be released without being in public git history (ADR-114).
#   `--licence-key FILE` replaces the bundled public key **and** the pinned digest together (ADR-114):
#   a white-label or self-vendored build is a build, not a `wp-config.php` line.
#   `--dataset-base-url=URL` (or `ANTISPAM_DATASET_BASE_URL`) bakes the update-channel root into the
#   built `lean-antispam.php`; without it the channel makes zero requests (ADR-271). The default is
#   the public repository's `datasets/` served by raw.githubusercontent.
#   PHP_BIN / COMPOSER_BIN override the toolchain used for `composer install --no-dev`.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
php_bin="${PHP_BIN:-php}"
composer_bin="${COMPOSER_BIN:-composer}"
out="$root/dist"
format="zip"
edition="free"
from_worktree=0
pro_dir=""
licence_key=""
dataset_base_url="${ANTISPAM_DATASET_BASE_URL:-https://raw.githubusercontent.com/lean-antispam/lean-antispam/1.x/datasets}"

while [ $# -gt 0 ]; do
  case "$1" in
    --out) out="$2"; shift 2 ;;
    --out=*) out="${1#*=}"; shift ;;
    --tar) format="tar"; shift ;;
    --worktree) from_worktree=1; shift ;;
    --worktree=*) from_worktree=1; shift ;;
    --edition) edition="$2"; shift 2 ;;
    --edition=*) edition="${1#*=}"; shift ;;
    --pro-dir) pro_dir="$2"; shift 2 ;;
    --pro-dir=*) pro_dir="${1#*=}"; shift ;;
    --licence-key) licence_key="$2"; shift 2 ;;
    --licence-key=*) licence_key="${1#*=}"; shift ;;
    --dataset-base-url) dataset_base_url="$2"; shift 2 ;;
    --dataset-base-url=*) dataset_base_url="${1#*=}"; shift ;;
    -h|--help) sed -n '2,21p' "$0"; exit 0 ;;
    *) printf 'unknown argument: %s\n' "$1" >&2; exit 2 ;;
  esac
done

cd "$root"
mkdir -p "$out"
# `--out dist` is a relative path, and the archive is written after `cd "$stage"`: without this the
# file lands in `$stage/dist` and tar/zip fails with "Cannot open: No such file or directory".
out="$(cd "$out" && pwd)"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

case "$edition" in
  free|pro) ;;
  # `full` no longer exists: the paid half is a separate plugin, so there is no single archive that
  # carries both, and `org` is now simply the free build (ADR-084).
  org) printf 'note: --edition=org is now --edition=free (the catalog artifact)\n' >&2; edition="free" ;;
  *) printf 'unknown edition: %s (free|pro)\n' "$edition" >&2; exit 2 ;;
esac

# `zip` is not optional and a silent `.tar.gz` fallback is worse than a failure: WordPress installs
# a plugin only from a ZIP, and the workflows upload `dist/lean-antispam-*.zip` — on the self-hosted
# runner (no `zip` installed) the free build quietly produced a `.tar.gz` and the deploy failed two
# steps later with "link_stat …lean-antispam-*.zip: No such file or directory". Ask for `--tar`
# explicitly if that is really what is wanted.
if [ "$format" = "zip" ] && ! command -v zip >/dev/null 2>&1; then
  printf 'FAIL zip is not installed (a .tar.gz cannot be installed from wp-admin) — install zip or pass --tar\n' >&2
  exit 1
fi

# `git archive HEAD` is what a release ships (no untracked or half-edited file can leak in). The
# matrix leg (`bin/matrix-leg.sh`) asks for the working tree instead, so a fix can be measured before
# it is committed; `git ls-files` keeps the same "tracked files only" rule in both modes.
if [ "$from_worktree" = 1 ]; then
  # A throwaway commit of the working tree (nothing is moved, no branch touched) and then the same
  # `git archive` as a release: `.gitattributes` export-ignore rules still apply, so `.github/` and
  # other dev files stay out of the package.
  tree_ref="$(git stash create 2>/dev/null || true)"
  [ -n "$tree_ref" ] || tree_ref="HEAD"
  git archive "$tree_ref" | tar -x -C "$work"
else
  git archive HEAD | tar -x -C "$work"
fi

# ---- white-label / self-vendored key ---------------------------------------------------------
# The digest and the key are rewritten together, so the pin keeps meaning "this build's key"
# (ADR-114). A caller who replaces only the file gets a build that reports `Invalid` on every key.
if [ -n "$licence_key" ]; then
  [ -r "$licence_key" ] || { printf 'FAIL --licence-key is not readable: %s\n' "$licence_key" >&2; exit 1; }
  cp "$licence_key" "$work/license-key.pub"
  digest="$(tr -d '[:space:]' < "$work/license-key.pub" | sha256sum | awk '{print $1}')"
  sed -i -E "s/'[0-9a-f]{64}'/'$digest'/" "$work/src/Platform/WordPress/Support/VendorKey.php"
  printf 'licence key replaced from %s (sha256 %s)\n' "$licence_key" "$digest"
fi

# ---- update-channel root ---------------------------------------------------------------------
# The 1.2.0 build shipped no `ANTISPAM_DATASET_BASE_URL`, so `datasetBaseUrl()` was empty and the
# channel made zero requests while readme.txt promised updates (ADR-271, F-17). The constant is baked
# in here; `bin/release-check.sh` refuses a free artifact that lacks it.
case "$dataset_base_url" in
  https://*) ;;
  *) printf 'FAIL --dataset-base-url must be an https:// URL: %s\n' "$dataset_base_url" >&2; exit 1 ;;
esac
case "$dataset_base_url" in
  *"'"*|*'"'*|*[[:space:]]*) printf 'FAIL --dataset-base-url carries a quote or whitespace: %s\n' "$dataset_base_url" >&2; exit 1 ;;
esac
entry="$work/lean-antispam.php"
[ -f "$entry" ] || { printf 'FAIL cannot find lean-antispam.php in the staged tree\n' >&2; exit 1; }
sed -i "s|define( 'ANTISPAM_MIN_PHP', '8.1' );|define( 'ANTISPAM_MIN_PHP', '8.1' );\n\tdefine( 'ANTISPAM_DATASET_BASE_URL', '$dataset_base_url' );|" "$entry"
grep -q "define( 'ANTISPAM_DATASET_BASE_URL'," "$entry" || { printf 'FAIL could not inject ANTISPAM_DATASET_BASE_URL into lean-antispam.php\n' >&2; exit 1; }
printf 'update channel: %s\n' "$dataset_base_url"

# ---- pro: the add-on package ---------------------------------------------------------------
if [ "$edition" = "pro" ]; then
  pro_src="${pro_dir:-$work/pro}"
  [ -d "$pro_src" ] || { printf 'FAIL no add-on source: pass --pro-dir=<path> (ADR-114) or commit pro/ before packaging\n' >&2; exit 1; }

  version="$(grep -E '^[[:space:]]*\*[[:space:]]*Version:' "$pro_src/lean-antispam-pro.php" | head -1 | tr -dc '0-9.\n')"
  [ -n "$version" ] || { printf 'FAIL cannot read Version from lean-antispam-pro.php\n' >&2; exit 1; }

  # WordPress installs a folder, so the archive has one: `lean-antispam-pro/`.
  stage="$work/stage"
  mkdir -p "$stage/lean-antispam-pro"
  cp -a "$pro_src/." "$stage/lean-antispam-pro/"

  if [ "$format" = "zip" ] && command -v zip >/dev/null 2>&1; then
    artifact="$out/lean-antispam-pro-${version}.zip"
    rm -f "$artifact"
    ( cd "$stage" && zip -qr "$artifact" lean-antispam-pro )
  else
    artifact="$out/lean-antispam-pro-${version}.tar.gz"
    rm -f "$artifact"
    ( cd "$stage" && tar czf "$artifact" lean-antispam-pro )
  fi

  printf 'package: %s (%s)\n' "${artifact#"$root"/}" "$(du -h "$artifact" | cut -f1)"

  if [ "${artifact##*.}" = "zip" ]; then
    listing="$(unzip -l "$artifact" | awk 'NR>3 {print $4}')"
  else
    listing="$(tar tzf "$artifact")"
  fi

  # The add-on is useless without its entry file and its paid rows — and it must not smuggle in the
  # free plugin, which WordPress.org reviews on its own.
  for required in \
    'lean-antispam-pro/lean-antispam-pro.php' \
    'lean-antispam-pro/autoload.php' \
    'lean-antispam-pro/uninstall.php' \
    'lean-antispam-pro/src/PlanTable.php' \
    'lean-antispam-pro/src/WpLicenseProvider.php' \
    'lean-antispam-pro/src/WpCustomListStore.php' \
    'lean-antispam-pro/src/CustomListsTable.php' \
    'lean-antispam-pro/src/ExportHandler.php' \
    'lean-antispam-pro/src/RetentionCeiling.php' \
    'lean-antispam-pro/src/SuppressHandler.php' \
    'lean-antispam-pro/src/DecisionLogSection.php' \
    'lean-antispam-pro/src/PowChallenge.php' \
    'lean-antispam-pro/src/OrderScoringListener.php' \
    'lean-antispam-pro/src/StrikeLedger.php' \
    'lean-antispam-pro/src/RepeatOffenderDetector.php' \
    'lean-antispam-pro/src/CampaignHashDetector.php' \
    'lean-antispam-pro/assets/pow.js'; do
    grep -qx -- "$required" <<<"$listing" || { printf 'FAIL add-on package is missing %s\n' "$required" >&2; exit 1; }
  done
  for forbidden in 'lean-antispam-pro/lean-antispam.php' 'lean-antispam-pro/vendor/' 'lean-antispam-pro/tests/' 'lean-antispam-pro/docs/'; do
    if grep -q -- "^$forbidden" <<<"$listing"; then
      printf 'FAIL add-on package ships %s\n' "$forbidden" >&2
      exit 1
    fi
  done

  size_limit=$((3 * 1024 * 1024))
  size_bytes="$(wc -c < "$artifact")"
  [ "$size_bytes" -le "$size_limit" ] || { printf 'FAIL add-on package is %s bytes (budget %s)\n' "$size_bytes" "$size_limit" >&2; exit 1; }
  printf 'add-on package verified: entry file, paid rows, no free plugin, %s bytes\n' "$size_bytes"
  exit 0
fi

# ---- free: the WordPress.org artifact ------------------------------------------------------
# The paid half is not in the archive at all. This is the whole claim of L1, and a reviewer can check
# it with one `unzip -l | grep pro/` (ADR-083, ADR-084).
rm -rf "$work/pro"
if [ -e "$work/pro" ]; then
  printf 'FAIL cannot strip the add-on directory from the free build\n' >&2
  exit 1
fi

version="$(grep -E '^[[:space:]]*\*[[:space:]]*Version:' lean-antispam.php | head -1 | tr -dc '0-9.\n')"

PHP_BIN="$php_bin" "$composer_bin" install --working-dir="$work" --no-dev --no-scripts --no-interaction --prefer-dist >/dev/null

# The artifact is the whole runtime: generated autoloader yes, the lock file no.
# composer.json stays in: Plugin Check warns when vendor/ ships without its manifest (ADR-041).
rm -f "$work/composer.lock"

# WordPress installs a folder, and `wp plugin install --force` replaces `<slug>/` — an archive with
# files at its root is unpacked into a throwaway `lean-antispam-1.2.0-XXXX` directory and the old
# plugin stays in place (found on staging: the free plugin kept its Dec-24 code while the add-on was
# new, and the site fatalled on a constant the old free build did not have; ADR-163).
stage="$work/pkg"
mkdir -p "$stage/lean-antispam"
tar -C "$work" --exclude=./pkg -cf - . | tar -C "$stage/lean-antispam" -xf -

if [ "$format" = "zip" ] && command -v zip >/dev/null 2>&1; then
  artifact="$out/lean-antispam-${version}.zip"
  rm -f "$artifact"
  ( cd "$stage" && zip -qr "$artifact" lean-antispam )
else
  artifact="$out/lean-antispam-${version}.tar.gz"
  rm -f "$artifact"
  ( cd "$stage" && tar czf "$artifact" lean-antispam )
fi

printf 'package: %s (%s)\n' "${artifact#"$root"/}" "$(du -h "$artifact" | cut -f1)"
if [ "${artifact##*.}" = "zip" ]; then
  deps="$(unzip -l "$artifact" | grep -c 'vendor/psr')"
else
  deps="$(tar tzf "$artifact" | grep -c 'vendor/psr')"
fi
printf 'runtime deps present: %s files under vendor/psr\n' "$deps"
[ "$deps" -gt 0 ] || { printf 'FAIL no runtime dependencies in the package (unpacked install would break)\n' >&2; exit 1; }

# Dev paths must not leak into the artifact, and the size budget is a release gate (T15.4).
if [ "${artifact##*.}" = "zip" ]; then
  listing="$(unzip -l "$artifact" | awk 'NR>3 {print $4}')"
else
  listing="$(tar tzf "$artifact")"
fi
for dev in composer.lock phpunit.xml phpcs.xml phpstan.neon docker-compose.yml infection.json5 reasonix.toml bench-baseline.json; do
  if grep -qx -- "lean-antispam/$dev" <<<"$listing"; then
    printf 'FAIL dev path in package: %s\n' "$dev" >&2
    exit 1
  fi
done
for dir in tests/ docs/ bin/ pro/ .github/ deploy/; do
  if grep -q -- "^lean-antispam/$dir" <<<"$listing"; then
    printf 'FAIL dev directory in package: %s\n' "$dir" >&2
    exit 1
  fi
done
if grep -q 'AntiSpam/Pro/' <<<"$listing"; then
  printf 'FAIL the free package still carries the paid namespace\n' >&2
  exit 1
fi
size_limit=$((3 * 1024 * 1024))
size_bytes="$(wc -c < "$artifact")"
[ "$size_bytes" -le "$size_limit" ] || { printf 'FAIL package is %s bytes (budget %s)\n' "$size_bytes" "$size_limit" >&2; exit 1; }
printf 'package contents verified: no dev paths, no paid half, %s bytes\n' "$size_bytes"
