#!/usr/bin/env bash
# Mutation gate (docs/TESTING.md T11, docs/PLAN.md S6): PCOV coverage, then Infection on src/Core.
#
# Why a script and not a one-liner in composer.json: Infection needs a coverage report *and* a
# JUnit report in the same directory, and the coverage driver has to be enabled for the PHP that
# PHPUnit runs under. Doing it in two explicit steps keeps `--skip-initial-tests` honest — the
# suite must be green before mutants are scored (set -e).
#
# Usage: bin/mutation.sh [extra infection flags]
#   INFECTION_THREADS=4 PHP_BIN=/path/to/php bin/mutation.sh --only-covered
set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$root"

php_bin="${PHP_BIN:-php}"
threads="${INFECTION_THREADS:-4}"
cov_dir="${TMPDIR:-/tmp}/anti-spam-infection"

if ! command -v "$php_bin" >/dev/null 2>&1; then
  printf 'SKIP test:mutation: %s not found\n' "$php_bin" >&2
  exit 0
fi

# ADR-015: an unavailable gate is reported, never faked. A loaded-but-disabled PCOV still counts:
# the coverage step below turns it on for its own process only (keeping benchmarks honest).
if ! "$php_bin" -r 'exit( ( extension_loaded( "pcov" ) || extension_loaded( "xdebug" ) ) ? 0 : 1 );'; then
  printf 'SKIP test:mutation: no coverage driver (install php-*-pcov or php-*-xdebug)\n' >&2
  exit 0
fi

rm -rf "$cov_dir"
mkdir -p "$cov_dir"

printf '==> coverage (phpunit, pcov)\n'
# Only the unit suite seeds the coverage report: `phpunit` with no --testsuite runs every suite in
# phpunit.xml, including integration (which needs a real WordPress) and billing (which fails when
# run outside its own ordering), so Infection never started.
"$php_bin" \
  -d pcov.enabled=1 \
  -d pcov.directory=src \
  -d pcov.exclude='~vendor~' \
  vendor/bin/phpunit \
  --testsuite=unit \
  --coverage-xml="$cov_dir" \
  --log-junit="$cov_dir/junit.xml" \
  >/dev/null

if [ ! -d "$cov_dir/index.xml" ] && [ ! -f "$cov_dir/index.xml" ]; then
  printf 'FAIL test:mutation: coverage report missing in %s\n' "$cov_dir" >&2
  exit 1
fi

printf '==> infection (src/Core, %s threads)\n' "$threads"
"$php_bin" vendor/bin/infection \
  --threads="$threads" \
  --coverage="$cov_dir" \
  --skip-initial-tests \
  --min-msi=70 \
  --min-covered-msi=80 \
  "$@"
