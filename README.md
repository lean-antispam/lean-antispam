# Lean-AntiSpam

Local-first anti-spam engine for WordPress — and, through the same Core, for other platforms.
No cloud calls, no API key, no visitor data leaves the site.

> Status: **stage S0 (bootstrap)**. No detection logic yet by design — see `docs/PLAN.md`
> for the stage gates and the readiness tracker.

## Why this exists

Cloud anti-spam services are a latency hop, an uptime dependency and a data transfer to a
third party. This project scores submissions locally from bundled datasets and optional,
explicitly enabled enrichment — so a downed remote service can never break a checkout, and
`wp-admin` never phones home.

## Layout

| Path | Role |
| --- | --- |
| `src/Core/` | platform-agnostic engine (ports, domain, pipeline) — no WordPress symbols |
| `src/Core/Contract/` | ports (interfaces, ≤3 methods each) |
| `src/Platform/WordPress/` | the only place allowed to call WP APIs |
| `src/Platform/<Name>/` | further adapters (standalone, Node façade) — zero Core edits |
| `tests/` | `Unit`, `Arch`, then `Property`, `Corpus`, `Contract`, `Integration`, `Security`, `Chaos`, `Perf`, `E2E` per stage |
| `datasets/` | versioned, hash-pinned, licensed data files (57 702 disposable domains, 1 320 Tor exits) |
| `docs/` | `PLAN.md` (stages + tracking), `ARCHITECTURE.md`, `TESTING.md`, `DECISIONS.md`, `PLATFORMS.md` (running the engine outside WordPress) |

## What the WordPress adapter covers

| Entry point | Hook |
| --- | --- |
| Comments | `pre_comment_approved` (spam / pending) |
| Registrations | `registration_errors` |
| Password resets | `lostpassword_errors` |
| WooCommerce checkout | `woocommerce_after_checkout_validation` |
| Contact Form 7 | `wpcf7_spam` |
| Elementor Pro forms | `elementor_pro/forms/validation` |
| WPForms | `wpforms_process` |
| Gravity Forms | `gform_entry_is_spam` |
| Fluent Forms | `fluentform/validate_input_item_input_text` |

Settings live under **Settings → Lean-AntiSpam** (capability `manage_options`, nonce via the Settings API,
sanitised and range-clamped server-side). Translations: `languages/lean-antispam.pot` is generated with
`wp i18n make-pot`; every key is listed in `src/Platform/WordPress/Support/TranslationKeys.php`.

## Security and privacy guarantees

| Rule | Where it is enforced |
| --- | --- |
| Every privileged action needs `manage_options` | `tests/Security/CapabilityMatrixTest.php` |
| Every REST route has a permission callback + validated args | same file, asserted over the registered route table |
| Every value in SQL is bound (`prepare()`); only table names are concatenated | `XssAndSqlHygieneTest::test_sql_calls_are_prepared` |
| No output escapes: stored values are escaped at render | `XssAndSqlHygieneTest` (8-payload corpus) |
| Outbound requests cannot reach loopback/private/metadata ranges | `Core\Support\UrlGuard` + `tests/Security/UrlGuardTest.php` |
| Secrets are never echoed back, logged or put in cache keys | `tests/Security/SecretsTest.php` |
| GDPR: export is a hash + row count, erasure removes both tables | `tests/Privacy/PrivacyTest.php` |
| Dependencies: no advisories | `composer audit` (in `composer ci`) |

## Toolchain (no root, no Docker required)

If the machine has no `php`/`composer` and the Docker daemon is unavailable, `bin/dev-php.sh`
installs a local PHP CLI + Composer from distro packages inside a prefix — nothing outside it is touched:

```bash
bin/dev-php.sh                       # → $HOME/.local/share/anti-spam-toolchain
eval "$(bin/dev-php.sh --print-path)"   # export PATH + PHPRC
composer install
composer ci
```

Verified end-to-end from an empty prefix (PHP 8.3.6 + Composer 2.11.3).

A real database and a real WordPress (also without root, also without Docker):
`bin/dev-db.sh` starts MariaDB on `127.0.0.1:3307`; the full recipe lives in
[`docs/LOCAL-WP.md`](docs/LOCAL-WP.md) and ends with `docs/examples/wp-smoke.php`, which asserts
activation → tables → guards → allow-list → hash-only storage on a live site.

## Guarding your own forms

The plugin scores a form it does not know about through the `antispam_judge` filter (same pipeline,
thresholds, allow list, rate limit and decision log as every built-in guard):

```php
$verdict = apply_filters( 'antispam_judge', array(), $_POST, 'contact_form' );
// array{ action: 'allow'|'challenge'|'review'|'block', score: int, reasons: list<string>, blocked: bool }
```

Read fields: `comment` (`content` / `message` also accepted), `email`, `antispam_hp`,
`website_url_confirm`, `antispam_ts`, `user_agent`. Kind: `comment`, `registration`, `checkout`,
`contact_form`, `api` (unknown falls back to `comment`). A failure inside the plugin answers `allow`
(fail-open); returning a non-empty array from an earlier callback overrides the hook.

## Development

Requires PHP ≥ 8.1 and Composer 2. Tested on PHP 8.1–8.6.

```bash
composer install
composer ci          # static (PHPStan 9 + WPCS) + architecture + unit
composer lint:fix    # WPCS autofix
composer arch:test   # architecture rules only
composer test:coverage  # unit tests + line coverage for src/Core (target ≥ 90%)
composer bench:scoring
composer release:check
```

Architecture rules are enforced as tests (`tests/Arch/`), not as review etiquette: Core
purity, import direction, finality, no empty `catch`, no superglobals outside the WordPress
adapter, port size limits and a committed port-signature snapshot.

## License

GPL-2.0-or-later — see `LICENSE`. Runtime dependencies are PSR interfaces (MIT) and are
vendored into the release package at packaging time (stage S7).
