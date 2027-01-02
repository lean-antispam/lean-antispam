#!/usr/bin/env bash
# Release gates — docs/TESTING.md T15 and docs/PLAN.md S7.
# Every check either passes or stops the release; missing optional tooling is reported, not silenced.
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

fail() { printf 'FAIL %s\n' "$1" >&2; exit 1; }
note() { printf 'OK   %s\n' "$1"; }
skip() { printf 'SKIP %s\n' "$1"; }

# 1. Composer manifest.
composer validate --strict --no-check-publish >/dev/null || fail "composer.json is invalid"
note "composer.json valid"

# 2. Static gate + architecture + unit tests.
composer ci >/dev/null || fail "composer ci is red"
note "composer ci green"

# 3. Version consistency: header == CHANGELOG == readme.txt Stable tag.
header_version="$(grep -m1 -E '^[[:space:]]*\*[[:space:]]*Version:' lean-antispam.php | tr -dc '0-9.\n')"
[ -n "$header_version" ] || fail "cannot read Version from lean-antispam.php"

changelog_version="$(grep -m1 -oE '^## \[?[0-9]+\.[0-9]+\.[0-9]+\]?' CHANGELOG.md | tr -dc '0-9.\n')"
[ "$header_version" = "$changelog_version" ] || fail "version mismatch: lean-antispam.php=$header_version CHANGELOG.md=$changelog_version"
note "version $header_version consistent (header + changelog)"

if [ -f readme.txt ]; then
  stable_version="$(grep -m1 -E '^Stable tag:' readme.txt | awk '{print $3}')"
  [ "$stable_version" = "$header_version" ] || fail "version mismatch: readme.txt Stable tag=$stable_version"
  note "readme.txt Stable tag matches"
fi

# 4. Dataset manifest must be hash-pinned and current.
php bin/hash-dataset.php --check >/dev/null || fail "datasets/manifest.json is stale"
note "dataset manifest current"

# 4b. The artifact the update channel serves must be reproducible from datasets/ (ADR-073).
artifact_dir="$(mktemp -d)/datasets"
php bin/publish-datasets.php --out="$artifact_dir" >/dev/null || fail "cannot build the dataset artifact"
php bin/publish-datasets.php --out="$artifact_dir" --check >/dev/null || fail "dataset artifact does not match datasets/"
rm -rf "$(dirname "$artifact_dir")"
note "dataset artifact reproducible"

# 4c. The compiled artifacts are what the provider loads, so they must be reproducible from datasets/
# (ADR-090): a stale .bloom is a list that silently stops matching the JSON it claims to mirror.
php bin/compile-datasets.php --check >/dev/null || fail "compiled dataset artifacts are stale — run composer dataset:compile"
note "compiled dataset artifacts current"

# 5. Packaging: `git archive` must not ship hidden or dev files (WordPress.org rejects them).
if git rev-parse --git-dir >/dev/null 2>&1; then
  package_dir="$(mktemp -d)"
  git archive HEAD | tar -x -C "$package_dir"
  hidden="$(find "$package_dir" -name '.*' -not -name '.' -not -name '..' | head -5)"
  [ -z "$hidden" ] || { printf 'FAIL hidden files in package:\n%s\n' "$hidden" >&2; rm -rf "$package_dir"; exit 1; }
  for dev in tests docs bin deploy 'phpstan.neon' 'phpcs.xml' 'phpunit.xml' '.github' docker-compose.yml infection.json5 reasonix.toml bench-baseline.json; do
    [ ! -e "$package_dir/$dev" ] || { printf 'FAIL dev path shipped: %s\n' "$dev" >&2; rm -rf "$package_dir"; exit 1; }
  done
  rm -rf "$package_dir"
  note "package excludes hidden and dev files"
else
  skip "packaging check (not a git repository)"
fi

# 5a. The licence public key is pinned (ADR-114). The digest in `VendorKey::PINNED` and the file that
# ships must agree: if they drift, every key — including a genuine one — verifies as `Invalid`, which is
# the most expensive bug this product can have (ADR-096). `bin/build-package.sh --licence-key=` rewrites
# both together for a white-label build; anything else is a mistake, not a configuration.
if [ -f license-key.pub ]; then
  pinned_digest="$(grep -oE "'[0-9a-f]{64}'" src/Platform/WordPress/Support/VendorKey.php | tr -d "'" | head -1)"
  [ -n "$pinned_digest" ] || fail "VendorKey has no pinned licence-key digest (ADR-114)"
  key_digest="$(tr -d '[:space:]' < license-key.pub | sha256sum | awk '{print $1}')"
  [ "$pinned_digest" = "$key_digest" ] || fail "license-key.pub sha256 ($key_digest) != VendorKey::PINNED ($pinned_digest) — rebuild with --licence-key= or update the pin"
  note "licence public key pinned (${key_digest%????????????????????????????????????????????????????}…)"
fi

# 5a2. Mint tooling never ships (ADR-114): the private half lives in the owner's password manager or a
# CI secret, so no file a customer installs may know how to mint a key or where the secret is named.
if grep -rIl --include='*.php' --exclude-dir=tests --exclude-dir=docs --exclude-dir=bin \
  -E 'ANTISPAM_LICENSE_PRIVATE_KEY|antispam_license_mint' src pro lean-antispam.php uninstall.php >/dev/null 2>&1; then
  fail "mint tooling or the private-key name leaked into the plugin source (ADR-114)"
fi
note "no mint tooling in the plugin source"

# 5b. Source size budget (≤3 MB): the bytes that ship, not the working tree.
# The old form measured `du -sb .` minus a hand-written exclude list, so anything else living in the
# checkout counted: `site/`, `deploy/`, `build/` scratch, editor leftovers. The tree drifted past 3 MB
# while the shipped sources were still 3.0 MB, and the gate reported a size nobody ships
# (ADR-167). `git archive` honours `.gitattributes` export-ignore, so this is exactly the source set
# the package is built from. The artifact itself (with its vendor/) is measured in 5c.
if git rev-parse --git-dir >/dev/null 2>&1; then
  # Two paths ride in the archive but never in the free package: `pro/` is the add-on (a separate
  # plugin, stripped by build-package.sh — ADR-084) and `composer.lock` is dropped after the
  # `composer install --no-dev` the artifact build runs (ADR-041). Counting them measured a tree
  # nobody ships — 460 KB of another product — so the free source set is the archive minus those two.
  size_bytes="$(git archive HEAD | tar -xO --exclude='pro/*' --exclude='composer.lock' | wc -c | tr -d '[:space:]')"
else
  size_bytes="$(du -sb \
    --exclude=vendor --exclude=node_modules --exclude=.git --exclude=tests --exclude=docs \
    --exclude=.github --exclude=build --exclude=coverage --exclude=.phpunit.cache --exclude=dist \
    --exclude=site --exclude=deploy \
    . | cut -f1)"
fi
size_limit=$((3 * 1024 * 1024))
[ "$size_bytes" -le "$size_limit" ] || fail "package size ${size_bytes}B exceeds 3 MB budget"
note "source size ${size_bytes}B within budget"

# 5c. The built artifact, when present, is the thing users install: check it too.
artifact=""
for candidate in \
  "dist/lean-antispam-${header_version}.zip" \
  "dist/lean-antispam-${header_version}.tar.gz"; do
  [ -f "$candidate" ] && artifact="$candidate" && break
done

if [ -n "$artifact" ]; then
  artifact_bytes="$(wc -c < "$artifact")"
  [ "$artifact_bytes" -le "$size_limit" ] || fail "artifact $(basename "$artifact") is ${artifact_bytes}B (budget 3 MB)"
  if [ "${artifact##*.}" = "zip" ]; then
    listing="$(unzip -l "$artifact" | awk 'NR>3 {print $4}')"
  else
    listing="$(tar tzf "$artifact")"
  fi
  for dev in composer.lock phpunit.xml phpcs.xml phpstan.neon docker-compose.yml infection.json5 reasonix.toml bench-baseline.json; do
    grep -qx -- "lean-antispam/$dev" <<<"$listing" && fail "artifact ships a dev path: $dev (rebuild with bin/build-package.sh)"
  done
  for dir in 'tests/' 'docs/' 'bin/' '.github/' 'deploy/' 'account/'; do
    grep -q -- "^lean-antispam/$dir" <<<"$listing" && fail "artifact ships a dev directory: $dir (rebuild with bin/build-package.sh)"
  done
  grep -q 'vendor/autoload.php' <<<"$listing" || fail "artifact has no vendor/autoload.php (runtime deps missing)"
  grep -q 'languages/lean-antispam.pot' <<<"$listing" || fail "artifact has no POT file"

  # Without the vendor's public key every licence key verifies as Invalid, i.e. the paid half can
  # never be unlocked on a customer site (ADR-096).
  grep -qx 'lean-antispam/license-key.pub' <<<"$listing" || fail "artifact ships no license-key.pub — no licence key could ever verify (run bin/issue-license.php --keygen and commit the public half)"
  note "artifact carries the licence public key"
  # Without the constant `datasetBaseUrl()` is empty and the opt-in channel makes zero requests: the
  # 1.2.0 artifact shipped exactly that while readme.txt promised updates (ADR-271, F-17).
  if [ "${artifact##*.}" = "zip" ]; then
    entry_body="$(unzip -p "$artifact" lean-antispam/lean-antispam.php)"
  else
    entry_body="$(tar -xzOf "$artifact" lean-antispam/lean-antispam.php)"
  fi
  grep -q "define( 'ANTISPAM_DATASET_BASE_URL', 'https://" <<<"$entry_body" \
    || fail "artifact has no ANTISPAM_DATASET_BASE_URL — the update channel would make zero requests (rebuild with bin/build-package.sh)"
  note "artifact carries the update channel base URL"
  note "artifact $(basename "$artifact") verified (${artifact_bytes}B, vendor present, no dev paths)"

  # 5d. Signature: the vendor's public key is in the repository, so this checks the build the way a
  # suspicious user would — before installing it (ADR-081).
  if [ -f release-key.pub ]; then
    if [ -f "$artifact.sig" ]; then
      php bin/sign-release.php --verify "$artifact" >/dev/null || fail "release signature does not verify for $(basename "$artifact")"
      note "release artifact signed and verified"
    else
      fail "release-key.pub exists but $(basename "$artifact").sig does not — sign the artifact (bin/sign-release.php)"
    fi
  else
    skip "release signature (no release-key.pub yet — run php bin/sign-release.php --keygen and commit the public half)"
  fi

  # 5e. Edition split (L1, ADR-083, ADR-084): the catalog artifact carries no paid half at all —
  # not a row, not a licence field, nothing a reviewer could call a locked feature (Guideline 5).
  if grep -qE '^lean-antispam/pro/|AntiSpam/Pro/' <<<"$listing"; then
    fail "the catalog artifact carries the paid half — rebuild with bin/build-package.sh --edition=free"
  fi
  for paid in \
    'src/Platform/WordPress/Admin/ExportHandler.php' \
    'src/Platform/WordPress/Admin/SuppressHandler.php' \
    'src/Platform/WordPress/Hook/PowChallenge.php' \
    'src/Platform/WordPress/Hook/OrderScoringListener.php' \
    'src/Platform/WordPress/Support/RetentionCeiling.php' \
    'assets/pow.js'; do
    if grep -qx -- "lean-antispam/$paid" <<<"$listing"; then
      fail "the catalog artifact still carries $paid — it belongs to the add-on (ADR-086)"
    fi
  done
  grep -qx 'lean-antispam/src/Platform/WordPress/Admin/UpgradeNotice.php' <<<"$listing" \
    || fail "the catalog artifact is missing the upgrade notice — it belongs to the free build (ADR-238)"
  note "catalog artifact ships no paid half"
else
  skip "artifact check (run bin/build-package.sh to produce dist/lean-antispam-${header_version}.zip)"
fi

# 5f. The add-on package, when built, is what a customer installs: entry file, paid rows, and no copy
# of the free plugin (that one ships through the directory, reviewed on its own — ADR-084).
pro_artifact=""
for candidate in dist/lean-antispam-pro-*.zip dist/lean-antispam-pro-*.tar.gz; do
  [ -f "$candidate" ] && pro_artifact="$candidate" && break
done

if [ -n "$pro_artifact" ]; then
  if [ "${pro_artifact##*.}" = "zip" ]; then
    pro_listing="$(unzip -l "$pro_artifact" | awk 'NR>3 {print $4}')"
  else
    pro_listing="$(tar tzf "$pro_artifact")"
  fi
  grep -qx 'lean-antispam-pro/lean-antispam-pro.php' <<<"$pro_listing" || fail "add-on package has no entry file"
  grep -qx 'lean-antispam-pro/src/PlanTable.php' <<<"$pro_listing" || fail "add-on package has no paid rows"
  grep -qx 'lean-antispam-pro/src/WpCustomListStore.php' <<<"$pro_listing" || fail "add-on package has no custom-list store"
  grep -qx 'lean-antispam-pro/src/ExportHandler.php' <<<"$pro_listing" || fail "add-on package has no export handler"
  grep -qx 'lean-antispam-pro/src/SuppressHandler.php' <<<"$pro_listing" || fail "add-on package has no suppress handler"
  grep -qx 'lean-antispam-pro/assets/pow.js' <<<"$pro_listing" || fail "add-on package has no proof-of-work script"
  grep -qx 'lean-antispam-pro/uninstall.php' <<<"$pro_listing" || fail "add-on package has no uninstall.php (its table would outlive it)"
  if grep -q '^lean-antispam-pro/lean-antispam.php' <<<"$pro_listing"; then
    fail "add-on package contains the free plugin — rebuild with bin/build-package.sh --edition=pro"
  fi
  note "add-on package $(basename "$pro_artifact") verified"
else
  skip "add-on package (run bin/build-package.sh --edition=pro)"
fi

# 6. WordPress.org Plugin Check (needs WP-CLI *and* the Plugin Check plugin inside a WP install).
# WP_PATH points at a WordPress install with this plugin *installed from the package* and
# `plugin-check` active (docs/LOCAL-WP.md §5); without it the command cannot find the plugin.
wp_path_args=()
[ -n "${WP_PATH:-}" ] && wp_path_args=(--path="$WP_PATH")
# WP-CLI writes its cache under $HOME by default, which can be read-only here.
export WP_CLI_CACHE_DIR="${WP_CLI_CACHE_DIR:-${TMPDIR:-/tmp}/wp-cli-cache}"

if command -v wp >/dev/null 2>&1 && wp help plugin check "${wp_path_args[@]}" >/dev/null 2>&1; then
  # The slug is what WordPress.org will call this plugin, and the only place that states it is the
  # header's Text Domain. Deriving it from the checkout directory name silently checks the wrong
  # plugin as soon as the two diverge (they did, on the rename to lean-antispam).
  slug="$(grep -m1 -E '^[[:space:]]*\*[[:space:]]*Text Domain:' lean-antispam.php | sed 's/.*Text Domain:[[:space:]]*//' | tr -d '[:space:]')"
  [ -n "$slug" ] || fail "cannot read Text Domain from lean-antispam.php"
  wp plugin check "$slug" --format=table "${wp_path_args[@]}" || fail "wp plugin check reported problems"
  note "wp plugin check clean"
else
  skip "wp plugin check (WP-CLI Plugin Check command unavailable — needs a WP install)"
fi

# 7. Translation template freshness (bundled i18n command works without a WP install).
if command -v wp >/dev/null 2>&1 && wp help i18n make-pot >/dev/null 2>&1; then
  mkdir -p languages
  # The generator stamps POT-Creation-Date every run, so compare content without that header.
  git show HEAD:languages/lean-antispam.pot 2>/dev/null | grep -v 'POT-Creation-Date' > "$root/.pot.head" || true
  wp i18n make-pot . languages/lean-antispam.pot --domain=lean-antispam --exclude=vendor,node_modules,tests,docs,dist >/dev/null 2>&1 || fail "cannot regenerate POT"
  grep -v 'POT-Creation-Date' languages/lean-antispam.pot > "$root/.pot.now" || true
  if ! diff -q "$root/.pot.head" "$root/.pot.now" >/dev/null; then
    rm -f "$root/.pot.head" "$root/.pot.now"
    fail "languages/lean-antispam.pot is stale (commit the regenerated POT)"
  fi
  rm -f "$root/.pot.head" "$root/.pot.now"
  git checkout -- languages/lean-antispam.pot 2>/dev/null || true
  note "POT current"
else
  skip "POT freshness (WP-CLI i18n command unavailable)"
fi

# 8. Bundled catalogues are compiled and current (ADR-110). No WP-CLI needed: the compiler is ours, so
# this check runs everywhere — including the machines that build the release.
po_files="$(ls languages/lean-antispam-*.po 2>/dev/null || true)"

if [ -z "$po_files" ]; then
  fail "no bundled catalogues in languages/ — expected at least uk"
fi

# shellcheck disable=SC2086
php bin/make-mo.php --check $po_files >/dev/null 2>&1 || fail "a languages/*.mo is stale (run composer i18n:compile)"

for po in $po_files; do
  mo="${po%.po}.mo"
  [ -f "$mo" ] || fail "$po has no compiled $mo"
  git ls-files --error-unmatch "$mo" >/dev/null 2>&1 || fail "$mo is not tracked by git (git archive would drop it from the package)"
done

note "catalogues compiled: $(printf '%s' "$po_files" | wc -w) locale(s)"

printf '\nrelease:check passed for %s\n' "$header_version"
