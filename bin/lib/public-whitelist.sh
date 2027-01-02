#!/usr/bin/env bash
# The public whitelist — one truth for `bin/public-tree-check.sh` (gate) and `bin/export-public-tree.sh`
# (the tree builder). Sourced, never executed: every function returns 0 when the entry may ship in the
# public free repository and 1 otherwise (ADR-123, docs/CODE-PROTECTION.md §7.1).

# Top-level entries of the public tree.
top_allowed() {
	case "$1" in
		.git) return 0 ;;
		src|tests|languages|assets|datasets|bin|docs|.github) return 0 ;;
		lean-antispam.php|uninstall.php|readme.txt|README.md|CHANGELOG.md|LICENSE|TRADEMARK.md) return 0 ;;
		SECURITY.md|license-key.pub|composer.json|composer.lock|phpcs.xml|phpstan.neon) return 0 ;;
		phpunit.xml|infection.json5|package.json|package-lock.json|tsconfig.json) return 0 ;;
		playwright.config.ts|.editorconfig|.gitattributes|.gitignore|.gitleaks.toml) return 0 ;;
	esac
	return 1
}

bin_allowed() {
	case "$1" in
		bench-early.php|bench-scoring.php|build-package.sh|compile-datasets.php|dev-db.sh|dev-docker.sh|dev-php.sh) return 0 ;;
		e2e-cf7-seed.php|e2e-env.sh|hash-dataset.php|make-mo.php|matrix-leg.sh|mutation.sh) return 0 ;;
		public-tree-check.sh|release-check.sh|wp-tests-env.sh|lib|refresh-datasets.php) return 0 ;;
	esac
	return 1
}

bin_lib_allowed() {
	case "$1" in
		dataset-manifest.php|public-whitelist.sh) return 0 ;;
	esac
	return 1
}

docs_allowed() {
	case "$1" in
		ARCHITECTURE.md|ADDON.md|PLATFORMS.md|TESTING.md|public|examples) return 0 ;;
	esac
	return 1
}

datasets_allowed() {
	case "$1" in
		disposable-domains.bloom|disposable-domains.idx|disposable-domains.json) return 0 ;;
		tor-exit-nodes.json) return 0 ;;
		LICENSE.md|README.md|manifest.json|revoked-licenses.json|revoked-licenses.sig|licenses) return 0 ;;
	esac
	return 1
}

github_allowed() {
	# dependabot.yml stays private: the public tree is one orphan commit rebuilt from private `main`, so
	# a dependency PR against it can never merge — it only opens branches nobody can use.
	case "$1" in
		workflows) return 0 ;;
	esac
	return 1
}

workflow_allowed() {
	# `ci.yml` carries the fast gates; `matrix.yml` is the nightly PHP x WP x database cross
	# (docs/TESTING.md T12, ADR-236). Both matrix jobs are gated on `vars.PUBLIC_TREE == 'true'`, so
	# the private monorepo stays a no-op — the cross only spends the mirror's free minutes.
	case "$1" in
		ci.yml|matrix.yml|datasets-refresh.yml) return 0 ;;
	esac
	return 1
}

# Directories that are whitelisted entry by entry; anything deeper inherits the entry's verdict.
sensitive_dirs() {
	printf '%s\n' bin bin/lib docs datasets .github .github/workflows
}

# public_path_allowed <path> — repo-relative path of a tracked file, no leading "./".
public_path_allowed() {
	local path="$1" top rest second third

	top="${path%%/*}"
	top_allowed "$top" || return 1

	rest="${path#"$top"/}"
	[ "$rest" != "$path" ] || return 0

	case "$top" in
		bin)
			second="${rest%%/*}"
			bin_allowed "$second" || return 1
			if [ "$second" = lib ]; then
				case "$rest" in
					lib/*) third="${rest#lib/}"; bin_lib_allowed "${third%%/*}" || return 1 ;;
				esac
			fi
			;;
		docs)
			second="${rest%%/*}"
			docs_allowed "$second" || return 1
			;;
		datasets)
			second="${rest%%/*}"
			datasets_allowed "$second" || return 1
			;;
		.github)
			second="${rest%%/*}"
			github_allowed "$second" || return 1
			if [ "$second" = workflows ]; then
				case "$rest" in
					workflows/*) third="${rest#workflows/}"; workflow_allowed "${third%%/*}" || return 1 ;;
				esac
			fi
			;;
	esac
	return 0
}

# Build artifacts and local leftovers are refused wherever they appear, whitelist or not.
leftover_name() {
	case "$1" in
		vendor|node_modules|dist|build|test-results|.idea|.reasonix|__pycache__|.DS_Store) return 0 ;;
	esac
	return 1
}

# Tests that drive private tooling (key minting, the payment site, server scripts). They stay in
# the private repository; in the public tree the code they call does not exist, so they must not ship.
private_tests() {
	printf '%s\n' \
		tests/Unit/DeployTemplatesTest.php \
		tests/Unit/LicenceVerifyTest.php \
		tests/Unit/LicensedDatasetTest.php \
		tests/Unit/LicenseIssuanceTest.php \
		tests/Unit/LicenseReissueTest.php \
		tests/Unit/AccountDeployTest.php \
		tests/Unit/BucketLayoutTest.php \
		tests/Unit/BuildArtifactTest.php \
		tests/Unit/PromisesTest.php \
		tests/Unit/MatrixWorkflowTest.php \
		tests/Unit/HooksTest.php \
		tests/Unit/NodeTypesTest.php \
		tests/Unit/PublishDatasetsTest.php \
		tests/Unit/SiteBuildTest.php \
		tests/I18n/LocaleParityTest.php \
		tests/Arch/NoHardcodedBrandTest.php
}

# is_private_test <repo-relative path>: 0 when the file must not ship.
is_private_test() {
	private_tests | grep -Fxq "$1"
}
