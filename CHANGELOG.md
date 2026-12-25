# Changelog

All notable changes to this project are documented here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); versioning: semver.
The top-most version heading must match `Version:` in `lean-antispam.php` (enforced by `composer release:check`).

## [Unreleased]

Nothing yet — see `docs/PLAN.md` S7 (WP.org publication, T12 matrix run) and S8 (billing adapter)
for what is still open.

## [1.2.0] - 2026-12-10

### Added

- Licensing boundary for the paid plans (`LicenseProviderInterface` port, `Entitlement`/`Plan`/
  `LicenseStatus` value objects, `NullLicenseProvider`, ADR-060). Core asks one question —
  "what is this site entitled to" — and a lapsed licence degrades gated features to Free instead of
  disabling protection. **No behaviour change yet**: nothing in the plugin is gated, no vendor SDK is
  bundled and no code calls a licence server.
- `Platform/Standalone` — the same engine for PHP hosts without WordPress (ADR-061): one folder of
  adapters (`settings` in a JSON file, buckets and suppressions in the PSR-16 cache you inject,
  translations from a key map, reputation answered as "not configured" without a call) and a
  `StandaloneBootstrap::create()` that returns a PSR-11 container with every port bound. **No file in
  `src/Core/` changed** — the portability claim is now a test (`--group=standalone`), not a promise.
  Plugin behaviour is untouched by this entry.
- Licensing for the paid plans is a **vendor-signed key** verified offline with Ed25519
  (`Shared\SignedLicenseKey`, ADR-062) — no SDK, no licence server call, no account needed to keep the
  plugin working. Plans are declared in one `PlanMatrix`; **the Free plan keeps everything 1.2 ships**,
  paid plans only add optional features, and an expired or invalid key degrades those features instead
  of touching detection. A licence key is one non-autoloaded option, removed on uninstall.
- "Plan and licence" block on the settings screen: a masked key field that shows the current plan and
  status, keeps the old key when a paste is invalid, and removes the key when the field is cleared.
- First paid feature is real rather than promised: plans with `PriorityDatasetRefresh` refresh the
  bundled datasets hourly instead of daily. **Free keeps the daily refresh** it already had (ADR-063).
- 14-day trial without a card (ADR-064): one click on the settings screen, every extra unlocked, one
  attempt per site, no nagging. When it ends the site returns to Free and the screen says so once —
  spam protection is never switched off.
- Refunds reach an offline install (ADR-065): refunded licence ids ship as a dated, hash-pinned list
  with the datasets. A listed key keeps its plan on screen and stops unlocking extras, and a list
  older than 30 days is ignored — an out-of-date copy must never revoke a licence that was reinstated.
- The licence's site budget is shown on the settings screen ("Sites: 2 of 5") with a warning when a
  multisite network is over it, and nothing is switched off: an offline key cannot see the other
  installs, so the vendor counts them, not the plugin (ADR-066).

## [1.1.0] - 2026-12-10

### Added

- Opt-in usage counters (`TelemetryInterface` port, `WpTelemetry` adapter, ADR-059). Disabled by
  default: nothing is read, written or sent until the box is ticked, and the only thing counted is
  the event list shown on the settings screen. **This version transmits nothing** — there is no
  endpoint; the numbers exist so the owner can see what a future opt-in upload would contain.
  Ticking the box off deletes the counters; uninstalling deletes the option.
- `TelemetryEvent`/`TelemetryName` value objects: property keys must be slugs, values are scalars
  capped at 100 characters, and keys that name personal data (`email`, `ip`, `content`, …) are
  refused, so a caller cannot turn telemetry into a data leak.

### Changed

- Settings screen gained a "Usage counters" section inside the existing form (no new admin route,
  no new capability check) with the disclosure text and the counters recorded so far.

## [1.0.0] - 2026-12-09

First stable release: a local-first anti-spam engine for WordPress that never calls a remote scoring service.

### Added

- Scoring engine with five detectors — honeypot, time trap, disposable-email domain, Tor exit node and
  multilingual text heuristics (keywords, link density, shouting, character flooding) — aggregated into
  one of four actions: allow, challenge, hold, block.
- Per-subject rate limiting as a pipeline decorator, keyed by salted HMAC subject hash (never the raw IP).
- Optional reputation lookup behind `ReputationProviderInterface`: no key, no call; the plugin fails open
  and logs the degradation when a provider is unreachable.
- Bundled, hash-pinned datasets: 57 702 disposable domains and 1 320 Tor exit addresses, refreshed from a
  manifest with atomic swap and rollback (`DatasetUpdater`), plus a revision cache.
- Per-site storage: `decisions` and `suppressions` tables created by versioned migrations
  (`MigrationRunner`, reversible `down()`), retention cron with a lock, suppression expiry.
- WordPress integration: 9 front-end guards (core comments, registration, login, lost password, pingback,
  WooCommerce review/registration/checkout), admin settings screen, REST routes `/summary` and
  `/suppressions` with `permission_callback`, sanitisation, validation and per-user throttling.
- Admin UI in the native WordPress style: thresholds, fail mode (`fail_open` default, `fail_closed` opt-in),
  allow-list, dataset status; API keys rendered masked and never echoed back.
- Privacy: personal-data exporter and eraser registered with the WordPress privacy tools, IPs and emails
  stored only as salted HMAC hashes, uninstall routine that removes tables, options and cron events.
- Uninstall and activation handlers with no side effects at file load; multisite-aware table creation.
- Test suite and gates: architecture tests (Core purity, layer direction), unit, contract, security (49
  tests: REST permissions, XSS corpus, SQL hygiene, SSRF `UrlGuard`), privacy, chaos, property and corpus
  suites, PHPStan level 9, WPCS, Infection, scoring benchmark, `bin/release-check.sh`.
- Documentation: `docs/ARCHITECTURE.md`, `docs/TESTING.md` (T0–T15), `docs/DECISIONS.md`,
  `docs/LOCAL-WP.md`, `docs/SUPPORT.md`, and a local-toolchain script for machines without root.

### Security

- Every SQL statement goes through `$wpdb->prepare()` (enforced by a test that scans `src/`).
- All REST routes require `manage_options`; public guard endpoints take no capabilities by design.
- Optional dataset/reputation HTTP calls are validated by `UrlGuard` (scheme, host, port, resolved
  addresses, link-local/metadata and IPv6 ULA ranges).

## [0.0.1] - 2026-12-09

### Added

- Initial skeleton: plugin header, strict types, autoload guard, uninstall guard.
