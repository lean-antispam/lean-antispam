# TESTING — the full matrix (resilience, security, performance)

The plan for the two artifacts (the Free build for WordPress.org and the paid add-on) is separate:
the feature-gate matrix (`FR-*`, `PR-*`), scenarios, manual checklists and gaps.

Every level has an **ID** (`T0`…`T15`), a gate command and what it proves. No level is "for later":
if a row is in the table, it is either green or it is a release blocker.

## 0. The pyramid and the time budgets

| Level | Tool | Speed | Where it runs | Required |
| --- | --- | --- | --- | --- |
| T0–T1 static/architecture | PHPStan 9, WPCS, arch tests | <20 s | every PR | blocker (**green**) |
| T2 unit | PHPUnit 11 | <5 s | every PR | blocker |
| T3 property | innocent/eris | <10 s | PR (Core changes) | blocker |
| T4 golden corpus | PHPUnit + fixtures | <30 s | PR | blocker when detectors change |
| T5 contract | PHPUnit (shared suite) | <15 s | PR | blocker |
| T6 integration | WP test suite + real MariaDB/WP (no Docker) | 1–3 min | PR | blocker |
| T7 e2e | Playwright | 2–3 min | PR (smoke), nightly (full) | smoke blocker |
| T8 security | PHPUnit + Playwright + scanners | 3–5 min | PR + nightly | blocker |
| T9 chaos/resilience | PHPUnit + toxiproxy/fault shim | 1–2 min | nightly | release blocker |
| T10 perf/load | PHPBench + k6 | 2–10 min | nightly | release blocker |
| T11 mutation | Infection | 10–20 min | nightly | release blocker |
| T12 compatibility matrix | GitHub Actions matrix | 20–40 min | nightly | release blocker |
| T13 i18n · T14 privacy · T15 release | scripts | <2 min | PR / release | blocker |

Targets: PR pipeline ≤ 6 min · nightly ≤ 45 min · flaky quarantine ≤ 48 h (after that: fix or
delete).

## T0 — Static analysis
`composer ci:static`
- PHPStan **level 9** + `strict-rules` + `deprecation-rules` + `bleedingEdge`; a baseline is forbidden
  for `src/Core`.
- WPCS (`WordPress-Extra`, `WordPress-Docs`) on `src/` + `lean-antispam.php`; `PHPCompatibilityWP`
  against min PHP 8.1.
- `composer validate --strict`, `composer audit`, `composer-require-checker` (no phantom
  dependencies).
- JS: `tsc --noEmit` (when there is TS), `node --check` on builds, ESLint.
- `wp plugin check <slug> --format=table` — 0 errors, 0 warnings on a release (T15).

## T1 — Architecture tests (what makes the "OOP rules" mechanical)
`composer ci:arch`
| ID | Check |
| --- | --- |
| T1.1 | `Core/` contains no WP symbols (`add_action`, `get_option`, `$wpdb`, `__`, `esc_*`) |
| T1.2 | import directions follow the §3 table in ARCHITECTURE (Core ↛ Platform, Platform ↛ Platform) |
| T1.3 | every `Core\Contract\*` has ≥1 implementation in every active adapter |
| T1.4 | every class is `final`, `abstract` or an `interface` (no "accidental" inheritance) |
| T1.5 | no empty `catch`, no `@`, `exit`/`die`, `echo`, `var_dump`, `error_log` |
| T1.6 | superglobals only in `Platform/WordPress/Adapter/` |
| T1.7 | interfaces have ≤3 methods; public methods have a return type and a docblock with `@param` |
| T1.8 | `readonly`/`final` for VOs; VOs have no setters and no public properties |
| T1.9 | port signatures match the snapshot (`tests/Arch/contracts.snapshot.json`) — a port change is a deliberate diff |
| T1.10 | no `rand()`/`time()`/`date()` in `Core/` (only `ClockInterface`/`RandomInterface`) |
| T1.11 | `Core/` does not import `src/Shared/` (the bootstrap injects infrastructure through ports) |

## T2 — Unit (pure PHP, no WP)
`composer test:unit` · coverage: `composer test:coverage` · target `Core` ≥ 90 % (actual at S1:
**97.7 %**, 424/434)

> Pitfall: a `@coversNothing` annotation in a test class makes PHPUnit **exclude** the code from
> coverage — the report shows 0 %. In this repo `@coversNothing` is forbidden; coverage is computed
> for all of `src/` (see `phpunit.xml` `<source>`).
- VOs: validation/normalisation of `IpAddress` (v4, v6, mapped, zone, CMS), `EmailAddress` (IDN,
  `+tag`), `UserAgent`.
- `Pipeline`: detector order, short-circuit on `Block`, an empty detector set.
- `Score`/`DecisionPolicy`: thresholds, `Action` configuration (allow/challenge/review/block),
  monotonicity.
- `RateLimiter` (token bucket): window, overflow, reset, concurrency (see T9.11).
- `Result`: `map`/`unwrapOr`/`isErr`, composition without exceptions.
- `CircuitBreaker`: closed→open→half-open transitions, counters, timeouts (with `FrozenClock`).
- `SuppressionStore` (in-memory adapter): allow/deny precedence, TTL.
- `DatasetReader`: parsing, duplicates, empty file, BOM, long lines.

## T3 — Property-based
`composer test:property`
- `IpAddress::fromString(s)->__toString()` roundtrip; `hash()` is deterministic and salt-dependent.
- `EmailAddress::normalized()` is idempotent (f(f(x)) = f(x)).
- Monotonicity: adding a `Detection` never lowers the `Score`.
- `Score` is always in `[0,100]` for any sequence of detections.
- `RuleCompiler` (if a DSL ever appears): compile ∘ parse = identity on valid rules.

## T4 — Golden corpus (quality regression)
`composer test:corpus` · the committed corpus (no PII, licensed)
- 5–10k labelled samples (spam/ham), for every `SubmissionKind`.
- Current implementation: `tests/Corpus/Support/CorpusGenerator.php` — a **synthetic** deterministic
  corpus of 5 000 samples (ADR-023). It catches scoring regressions but does **not** prove real
  accuracy: field data arrives in S10.
- Scoring snapshot: a score change of >±3 points for >1 % of the corpus = fail with a diff report.
- Quality budgets: FP ≤ 0.5 % on ham, recall ≥ 95 % on spam (separately for comments/checkout).
- Per-detector precision/recall: a detector that adds FP without a recall gain does not get merged.
- Localisation: separate UA/RU/EN/ES/DE sub-corpora (spam patterns are language-dependent).

## T5 — Contract (an LSP proof)
`composer test:contract`
One test suite runs against **every** adapter: `InMemory*` (the reference), `WordPress*`, future
`Standalone*`/`Node*`. The same scenario → the same behaviour. A new adapter without a green
contract does not exist.

## T5 — Contract (current implementation)

`composer test:contract` · `tests/Contract/` — abstract contracts (`SettingsRepository`,
`RateLimiter`) run against **every** adapter: `Wp*` (through Brain Monkey) and the in-memory
reference. The contract already found a real defect: `WpRateLimiter` rejected the very first request,
because after a window reset the local variables were not synchronised with the state.

## T6 — Integration (real WordPress, real database, no Docker)

`composer test:int` · `composer test:int:ms` · `tests/Integration/` · on WP 7.2 + MariaDB 10.11:
single-site **24 tests (3 skipped) / 159 assertions**, network **24 tests / 197 assertions** (~1–2 s).

`bin/wp-tests-env.sh` builds the stand out of what is already in the repository: the PHP toolchain
(`bin/dev-php.sh`), MariaDB (`bin/dev-db.sh`), the WordPress core served by the E2E stand
(`bin/e2e-env.sh`), plus the official `wordpress-develop` test library — a sparse clone whose tag is
picked to match the core `$wp_version` (`7.2` → `7.2.0`), so the library and the core are always the
same version. The PHPUnit Polyfills are downloaded into `$TMPDIR`, not into `composer.json`: they are
a test dependency that WordPress pulls along anyway.

The stand: `--setup` (idempotent) · `--run` (setup + `phpunit --testsuite=integration`) ·
`--run --multisite` (the same suite on a network) · `--status`.
The database is a separate `wordpress_tests` (network — `wordpress_tests_ms`) with the `wptests_`
prefix, so a run cannot touch the E2E stand's data; two databases rather than one, because a network
install writes extra tables.
CI: the `integration` leg (ubuntu-24.04, no `services:` — MariaDB and WordPress are installed by
scripts), both runs back to back.

| ID | Test | What it proves |
| --- | --- | --- |
| T6.1 | activation creates the tables | `dbDelta()` really ran: both tables, every index (`SHOW INDEX`) and every column are the ones from the migration |
| T6.2 | schema version | `antispam_schema_version` = the highest migration version, not the number of runs |
| T6.3 | repeated `migrate()` | 0 applied, data intact, the schema does not drift |
| T6.4 | `rollback(1)` → `migrate()` | only the rolled-back migration's table disappears, the rest and the data stay; re-migrating brings the table back **with its indexes** |
| T6.5 | `uninstall` | zero traces: tables, options, cron events and `antispam_rl_*` counters |
| T6.6 | a new site on the network | network activation runs once; every subsequent site gets **its own** tables via `maybeUpgrade()` on `plugins_loaded`, neighbouring tables are untouched |
| T6.7 | site isolation | a row written on site B is invisible on the main site — the `$wpdb` prefix really is per site |
| T6.8 | `uninstall()` on a network | it walks `get_sites()`: tables, options, cron and counters disappear on **every** site |
| T6.9 | REST registration | both routes (`/summary`, `/suppressions`) exist, and **every** handler has a callable `permission_callback` — a defect a class unit-test cannot see |
| T6.10 | capabilities | anonymous and subscriber → `403 antispam_forbidden` through a real `rest_do_request` |
| T6.11 | `args` validation | an admin gets the summary, `days` defaults to 30, `days=4000` → `400 rest_invalid_param` (not a silent clamp) |
| T6.12 | `POST`/`DELETE /suppressions` | a suppression really lands as a row in the table; an invalid address and a missing parameter → `400`, and the table still holds 1 row after them |
| T6.13 | mutation limit | 20 suppressions per minute pass, the 21st → `429 antispam_rate_limited` with `retry_after` in 1..60 s — this very test found the limiter defect (ADR-056) |
| T6.14 | cron schedule | activation schedules both events exactly once, a second `schedule()` adds nothing (a real `_get_cron_array()`, not a mock) |
| T6.15 | deactivation | `unschedule()` removes both events and the lock options |
| T6.16 | lock | while a job holds the lock, `isRunning()` = true, and a nested `run()` of the same event returns `false`; after the job the lock is released |
| T6.17 | stale lock | a lock older than its TTL (900 s on `FrozenClock`) is dropped and the job runs again — a crash does not block the site forever |
| T6.18 | clean comment | `wp_new_comment()` → `comment_approved = 1` and no row in `decisions`: the guard is not a wall (exactly the property the ADR-056 defect would break) |
| T6.19 | spam comment | a disposable domain + spam text → `spam`, and exactly one row in `decisions` with `action = block` |
| T6.20 | suppressed author | an address from `suppressions` passes with the same spam text (`1`, no decision row) — the allow path works on a real table |
| T6.22 | per-request decision cache | the same submission applied twice within one request: the same answer and **0** database queries (ADR-057) |
| T6.21 | query budget | `$wpdb->num_queries` between priorities 1 and 999 of the `pre_comment_approved` hook (core queries outside the window): allow 1–2, clean 4, block 5 → the ceiling of 5 is pinned by the test (it was 2–7 with a ceiling of 8). The measurement disproved the "≤ 2 queries per submission" promise in ARCHITECTURE/perf-report — corrected; the causes of the extra queries (the filter applied twice, `SHOW FULL COLUMNS` from `$wpdb->insert()`) are an open optimisation (S6) |

One **real plugin defect** was found right here: on the INSERT branch `LAST_INSERT_ID()` returns an
`option_id`, not the counter, so the limiter rejected the very first request in every new window
(T6.13, ADR-056).

Two pitfalls that cost runs (both are the environment, not the plugin):
- `WP_UnitTestCase` rewrites `CREATE/DROP TABLE` into `TEMPORARY`, while `dbDelta` creates **real**
  tables → `DROP TEMPORARY TABLE` against a real table is a silent no-op, and `rollback()`/`uninstall()`
  looked broken. Both filters are removed in `WordPressTestCase::set_up()`; isolation comes from
  `reset_plugin_state()` before and after the test, not from a transaction.
- `php -m | grep -q mysqli` under `pipefail` returns 141 (grep closes the pipe → SIGPIPE in php). The
  check now goes through a variable, as in ADR-052.

The budget test sets `$_SERVER['REMOTE_ADDR']`: without an address the guard has no key for the
limiter and would measure a shorter path than production. Wrapper filters that count **must return
`$approved`** — `null` reaches `wp_check_comment_data()` and WordPress itself decides "approved".

The comment tests disable WordPress's **own** rules (`comment_moderation`,
`comment_previously_approved`, `comment_max_links`, the flood filter): otherwise the core answers
first and `0`/`WP_Error` describes its settings, not the plugin's verdict. Because of
`executionOrder=depends,defects` a test that failed last time runs first — which is why every test
here builds its own state (post, texts, `schema`) instead of relying on order.

Multisite mode is enabled only by `WP_MULTISITE=1` (set by `--multisite`): tests that ask about a
network skip on a single-site run instead of pretending to be green.

Not covered yet (open): WooCommerce (HPOS on/off), form plugins (CF7/Fluent/Gravity/Elementor/
WPForms), the database query counter per submission.

## T7 — E2E (Playwright)
`npm run e2e` · `npm run typecheck` · smoke on PR, full on nightly

The stand is `bin/e2e-env.sh`: MariaDB (without root) + WordPress + the PHP built-in server, and no
Docker at all. Playwright brings it up itself through `webServer` in `playwright.config.ts`, so the
only command a person needs is `npm run e2e`; `npm run env` only prepares the stand, `npm run env:stop`
shuts the server down. The plugin in the stand is a **symlink to the working tree**, so the specs
always check the current code, not a copy. The default address is `http://127.0.0.1:8088`, the login
`admin / adminpass123` (overridable with `E2E_PORT`, `E2E_ADMIN_USER`, `E2E_ADMIN_PASS`).

| ID | Test | What it proves |
| --- | --- | --- |
| T7.1 | settings screen a11y | axe (WCAG 2.1 A/AA) 0 violations on the screen the plugin itself adds |
| T7.2 | login page a11y | the same on the entry point |
| T7.3 | comment form a11y | the same on the front end — where the user meets the plugin |
| T7.4 | skip link | the first Tab goes to `#wpbody-content`, not into the admin menu |
| T7.5 | control reachability | every form control is reachable by Tab and has a visible focus indicator |
| T7.6 | keyboard operation | the select changes with the arrows, the form saves with Enter, the state is restored |
| T7.7 | activation → first block | the readme.txt promise ("activate → protection works, no configuration"): activation **through the Plugins screen**, an anonymous comment with a disposable domain lands in Comments → Spam within the 60 s budget |
| T7.9 | licence block: label and axe | the key field has an accessible name (`<label for>`), so does the trial checkbox, and the whole screen passes axe — new controls do not break T7.1 |
| T7.10 | key in the browser | garbage in the field is not saved and shows a notice; a well-formed key comes back as `********` after saving (plaintext never travels back); clearing the field deletes the key |
| T7.11 | trial in the browser | the checkbox starts the trial, after a reload "Trial: Agency plan, N days left" and `dataset refresh: hourly` are visible, the checkbox is no longer shown |
| T7.8 | clean `debug.log` | not a single line with `AntiSpam`/`lean-antispam`/`antispam_` after the run (`WP_DEBUG_LOG` is on in the stand) |

State (2026-12-10): **8/8 green** on WordPress 7.2 + MariaDB 10.11.14 + PHP 8.3, ~42 s (T7.7 — 9.5 s
from the "Activate" click to the row in Spam).
The axe exclusions are not disabled rules but foreign elements: `#wpadminbar` and `#adminmenuwrap`
(the admin chrome) and `.wp-block-navigation__container` (the Twenty Twenty-Five theme navigation,
which breaks `list`).

Two stand pitfalls the specs work around deliberately: WordPress rejects a comment with the same text
twice ("Duplicate comment"), so the text is unique per run; the comment body is rendered twice in the
list (excerpt + hidden full text), so the row is found as `#the-comment-list tr` with `hasText`, not
with a bare `text=`.

Not covered yet (open): nonce expiry after 25 h, rule export/import, an RTL screenshot and locales,
`aria-live` for notices.

## T8 — Security
`composer test:security` · current state: **49 tests** (`tests/Security/`) — the capability matrix, an
XSS corpus, SQL hygiene, an SSRF corpus, secrets, REST codes. `wp plugin check` in CI against a WP
install.
| ID | Test |
| --- | --- |
| T8.1 | capability matrix: every action × (subscriber/contributor/editor/admin/super-admin/network) — the expected `403`/`200` |
| T8.2 | nonce: missing, expired, reused, a different user_id → denied |
| T8.3 | CSRF: `GET` does not change state; all mutations are `POST`/`DELETE` with a nonce |
| T8.4 | SQLi corpus (`' OR 1=1`, union, `%_`, `\x00`) → every query goes through `prepare`, the query log has no interpolation |
| T8.5 | XSS corpus (onerror, `<svg/onload>`, `javascript:`, `</textarea>`, mutation XSS) on every admin output |
| T8.6 | SSRF protection of our HTTP client: private ranges, `169.254.169.254`, `file://`, redirects to internal → block |
| T8.7 | path traversal in the dataset downloader (`../`, absolute paths, symlinks) |
| T8.8 | secrets: keys do not reach REST/logs/export; `debug.log` free of keys (regex scan) |
| T8.9 | header forgery: `X-Forwarded-For`/`CF-Connecting-IP` are honoured only from a trusted proxy |
| T8.10 | IP spoofing through IPv6-mapped, `::ffff:`, a zone (`%eth0`), a null byte |
| T8.11 | timing-safe comparison wherever hashes/tokens are compared |
| T8.12 | dependencies: `composer audit` + an OSV scan in CI with no high/critical |
| T8.13 | `uninstall` leaves no tables/options; a reinstall is clean |
| T8.14 | the rate limit cannot be dodged by changing the UA/headers (key = IP hash + action) |

## T9 — Resilience / chaos
`composer test:chaos` · fault shim + `FrozenClock`
| ID | Failure | Expected behaviour |
| --- | --- | --- |
| T9.1 | provider 500 | `FailOpen`, `ProviderDegraded` in the log, the page loads (**covered** by `DegradedUpstreamTest`) |
| T9.2 | 800 ms timeout | the budget is not exceeded, the degradation is recorded |
| T9.3 | DNS fail / TLS error | the same, without a retry storm (≤1 retry) |
| T9.4 | corrupt/truncated dataset JSON | the old version stays, the update is rolled back, there is an alert (**covered** by `DatasetUpdaterTest`) |
| T9.5 | dataset without a signature/hash | not applied (hash-pinned manifest) (**covered**) |
| T9.6 | cache unavailable/poisoned | recompute, no crash; foreign keys are not read |
| T9.7 | database gone / read-only | the form works, there is a degradation queue/log |
| T9.8 | memory_limit / OOM | large bodies are truncated to the limit (10 MB), no fatal |
| T9.9 | disk full while writing logs | logging does not block request handling (**covered** by `SafeLogger` + `DegradedUpstreamTest`) |
| T9.10 | partial write into storage | transactionality or an idempotent retry |
| T9.11 | 1000 concurrent from one IP | the rate limit is correct without a race (atomic increment) (**covered** by `RateLimitBurstTest`) |
| T9.12 | clock skew backwards/forwards | the "too fast" honeypot does not block a legitimate user |
| T9.13 | cron overlap | the lock keeps two runs from working at the same time (**covered** by `RevisionCacheAndCronTest`) |
| T9.14 | resubmitting the same form (double submit) | does not block the user, counted once |
| T9.15 | unicode/emoji/RTL/zero-width/base64 | stable scoring, no exceptions |
| T9.16 | empty/giant header, 1000 fields in a form | truncation, no 500 |
| T9.17 | circuit breaker open | after the cooldown — a half-open probe, then recovery |
| T9.18 | dataset update + a request at the same time | the reader sees either the old or the new version (atomic swap) (**covered**) |

## T10 — Performance / load
`composer bench` · `k6 run tests/Perf/api.js`
- Warm scoring: **p95 ≤ 5 ms**, cold ≤ 80 ms; a detector over 2 ms is a caching candidate.
  Actual at S6 (`tests/Bench/factory.php`, 2 000 iterations): p50 0.023 ms · p95 **0.026 ms** · p99
  0.039 ms · +0.04 MB.
- Cold start with the real datasets: `php bin/bench-scoring.php --dataset` — median of 5 rounds
  **32–36 ms**, worst round 48–80 ms (the first round also pays for class autoloading).
- Memory: ≤ 2 MB delta per submission.
- Throughput: 1 000 submissions/s on a single core (harness in `tests/Perf/`).
- Hosted API: p95 ≤ 80 ms, p99 ≤ 250 ms at 200 rps; the rate limit returns `429` with `Retry-After`.
- Early layer C (`composer bench:early`, `bin/bench-early.php`): p95 of one unsafe request with the
  owner's policy in force (20 routes · 3 address blocks · 2 bot lists) **≤ baseline + 0,05 ms**; actual
  2026-12-30: p50 0.0069 ms · p95 **0.0127 ms** · p99 0.0145 ms. Two invariants ride with the number: a
  safe method (GET) costs **zero** `peek()`/`consume()` calls, and it never builds the policy — moving
  the policy read above the method check fails the bench before a percentile moves.
- Dataset update: ≤ 3 s per 100k domains, without blocking requests.
- A regression of >20 % against the `main` baseline → fail (the baseline is committed).

## T11 — Mutation & coverage
`composer test:mutation`
- Infection on `src/Core`: **MSI ≥ 70 %**, `Covered MSI ≥ 80 %` — driven by `bin/mutation.sh` (PCOV
  coverage + JUnit into one directory, then `infection --coverage … --skip-initial-tests`; without a
  coverage driver the step honestly SKIPs). Actual at S6: MSI **80.9 %**, covered MSI **81.9 %**
  (764/947 kills).
- Coverage thresholds: `Core` ≥ 90 %, `Platform/WordPress` ≥ 70 %, `PlatformBootstrap` ≥ 80 %.
- A coverage drop of >1 % in a PR — fail (diff coverage).

## T12 — Compatibility matrix
Покроковий план під заяву сайту «WordPress 6.4 – 7.2 (tested)» (усі 9 ліній, а не лише краї) —
`docs/WP-COMPAT-PLAN.md`. Діапазон PHP 8.1–8.6 (нові лінії 8.5 і 8.6, гейт 6/6) і що оновити в
документації після них — `docs/PHP-COMPAT-PLAN.md`.

A nightly cron plus `workflow_dispatch`; a single leg can be run locally —
`bin/matrix-leg.sh --wp 6.4 --db mariadb`: 23 PHP×WP×{MySQL 8.0, MariaDB 10.11} combinations + 4
SQLite legs (the `sqlite-database-integration` drop-in, no database server)
- PHP **8.1 / 8.2 / 8.3 / 8.4 / 8.5 / 8.6** × WP **6.4 / 6.5 / 6.6 / 6.7 / 6.8 / 6.9 / 7.0 / 7.1 / 7.2 (latest)**
  (the full `Requires PHP` / `Tested up to` range; excludes PHP 8.1 × WP ≥ 7.0, PHP 8.4 × WP 6.4 and
  PHP 8.5/8.6 × WP 6.4–6.6 — an old WP line is not obliged to be deprecation-free on a new language).
- single-site / multisite / network-activated.
- MySQL 8.0 and MariaDB 10.11; SQLite mode (if we support it) — a separate job.
- WooCommerce: HPOS on/off; classic and block checkout.
- PHP 8.4–8.6: no deprecation warnings in `debug.log` (an assertion on an empty log).

`ci.yml → compatibility` stays on the two edges (6.4 + latest, PHP 8.1/8.3, MySQL/MariaDB,
single/multisite) for the minutes budget; the full 9-line cross lives in `matrix.yml` on the public
tree, and `workflow_dispatch` in `ci.yml` takes a `wp` line (6.4…7.1/`latest`) for a one-off run.

## T13 — i18n / l10n
`composer test:i18n`
- `wp i18n make-pot` → `git diff --exit-code languages/*.pot` (the POT is fresh).
- The WPCS sniff `WordPress.WP.I18n`: 0 hardcoded strings, text domain == slug.
- Plurals (`_n`) and `sprintf` placeholders — tests in 3 languages, RTL included.
- `load_plugin_textdomain` is **not** called: WP loads plugin translations itself (WordPress.org + the
  JIT loader from 6.8), and since 4.6 the function is discouraged (ADR-042, caught by `wp plugin
  check`); the translation does not break the settings screen.

## T14 — Privacy / GDPR
`composer test:privacy` · **6 tests**: an export without the address (hash + count only), an eraser
over both tables, hook registration, an invalid email is not looked up.
- `wp_privacy_personal_data_exporters` / `erasers` are registered and return real data.
- Uninstall on a live WP (verified 2026-12-09, WP 6.4 + WP 7.2 multisite): after `wp plugin uninstall`
  no tables remain (`wp_antispam_*`, per site on a network), no options (`antispam_settings`,
  `antispam_version`, `antispam_schema_version`), no cron events.
- Retention purge: records older than N days are deleted (a test with `FrozenClock`).
- Logs without PII: a regex scan for IPv4/IPv6/email over the test run → 0 matches.
- Hashes: the salt is per site and unpredictable; changing the salt does not break existing records
  (salt versioning).
- The DPA/privacy texts in `readme.txt` match the actual code (a checklist in DECISIONS).

## T15 — Release gates
`composer release:check`
1. `composer ci` (T0–T8) green + nightly (T9–T12) green on the same commit.
2. `wp plugin check` — 0 errors / 0 warnings; `composer validate --strict`. It runs with
   `WP_PATH=<wp install>` where the plugin is installed **from the package** and `plugin-check` is
   activated (otherwise the step honestly SKIPs).
3. Version: semver, `CHANGELOG.md`, `readme.txt` (`Stable tag`, `Tested up to`).
4. The package is ≤ 3 MB, without `vendor/` junk, `dist/` built, the `.pot` fresh.
   The artifact is checked by `bin/build-package.sh` itself (size budget, `vendor/autoload.php`, no dev
   paths), and `composer release:check` repeats those checks for the existing
   `dist/lean-antispam-<version>.*`.
5. Rollback: a downgrade N→N-1 does not break the schema (migrations have `down()`), a test on a
   database copy. Coverage: `MigrationRunnerTest::test_rollback_one_version_keeps_older_schema` and
   `MigrationsTest::test_downgrade_drops_only_the_newest_table`.
6. Tag + archive + SVN distribution; a smoke run on a clean WP install (docker) after publication.
   Publication first runs a dry run that shows the trunk/tags diff without committing; the
   post-publication smoke is `wp eval-file docs/examples/wp-smoke.php` on a clean site.

## Data and fixtures
- No real IPs/emails: only synthetic data and public corpora with a licence.
- Every corpus is versioned, with a hash; a corpus change is a separate PR with a quality diff report.
- `FrozenClock`, `FrozenRandom`, `InMemoryCache`, `SpyLogger` — mandatory for determinism.
- `sleep()` in tests is forbidden: inject time instead.

## Mapping to the stages

| Stage | Required levels |
| --- | --- |
| S0 | T0, T1 (empty), the CI skeleton |
| S1 | T0, T1, T2 |
| S2 | + T3, T4 |
| S3 | + T5, T6, T7(smoke), T13 |
| S4 | + T6 (migrations), T9.4–T9.6, T9.18 |
| S5 | + T8, T14, T7(a11y) |
| S6 | + T9 (full), T10, T11 |
| S7 | + T12, T15 |
| S8 | + T8.8, T15 (licensing) |
| S9 | + T5 for the new adapter, T10 (API load) |
| S10 | + T4 (ML), T10, T11 with raised thresholds |
