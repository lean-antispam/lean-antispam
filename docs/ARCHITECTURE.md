# ARCHITECTURE — local-first anti-spam engine

> **Перенесено (ADR-221, docs/SITE-LARAVEL-PLAN.md).** Сайт більше не статика в `site/`: сторінки, docs,
> changelog і переклади віддає Laravel-застосунок `account/` (`account/routes/site.php`,
> `account/resources/views/site/**`, `account/lang/<locale>/site.php`, `account/public/site/`).
> Цей файл лишається історією рішень; шляхи `site/…`, `bin/build-site*.php`, `composer site:check`
> і `site:i18n:check` більше не існують.


Status: **v1 (planned)** · Owner: solo dev + Reasonix · Enforced by: `composer ci:arch`

## 1. Style: hexagon (ports & adapters), not MVC, not full DDD

```
            ┌────────────────────────────┐
  input ───►│ Platform adapter (WP/Node) │──► Submission (VO)
            └──────────────┬─────────────┘
                           ▼
            ┌────────────────────────────┐
            │ Core: Pipeline → Detectors │  pure PHP, no WP, no I/O
            │   → Score → Decision       │
            └──────────────┬─────────────┘
                           ▼
            Ports: Reputation · Storage · Cache · Clock · Logger · HttpClient
                           ▼
            Adapters: WP options/transients · HTTP · datasets · in-memory (tests)
```

Why: the engine must be shippable as a WP plugin, a Node service and a standalone
SaaS with **zero Core edits** (REASONIX.md contract). Hexagon gives that with
interfaces only; full DDD/aggregates/events buys nothing at this size.

## 2. Tree

```
lean-antispam/
├── lean-antispam.php                 # WP entry: header, guards, bootstrap call only
├── src/
│   ├── Core/                     # namespace AntiSpam\Core — PURE, no WP, no superglobals
│   │   ├── Contract/             # ports: interfaces ONLY
│   │   ├── Domain/               # value objects, enums, entities
│   │   ├── Engine/               # Pipeline, ScoreAggregator, DecisionPolicy
│   │   ├── Detector/             # concrete detectors (pure strategies)
│   │   ├── Support/              # Result, Container, Strings, Clock helpers
│   │   └── Dataset/              # dataset readers over ProviderInterface
│   ├── Platform/
│   │   ├── WordPress/            # WP APIs only here (hooks, options, REST, i18n)
│   │   ├── WordPress/Adapter/    # port implementations for WP
│   │   └── Standalone/           # later: PSR-11 bootstrap, no platform
│   └── Shared/                   # SystemClock, SecureRandom, InMemoryCache — wired by bootstrap,
│                                 # never imported by Core (Core receives them via ports)
├── tests/{Unit,Property,Contract,Integration,E2E,Security,Chaos,Perf,Arch,Fixtures}
├── datasets/                     # versioned, licensed, hash-pinned JSON
├── docs/                         # PLAN, ARCHITECTURE, TESTING, DECISIONS
├── assets/, languages/, bin/
└── composer.json, phpunit.xml, phpstan.neon, phpcs.xml, package.json
```

## 3. Dependency rule (machine-checked)

Allowed import directions — everything else is a failing test (`tests/Arch/`):

| From | May use |
| --- | --- |
| `Core\*` | `Core\*`, PSR interfaces (`psr/log`, `psr/cache`, `psr/clock`, `psr/http-client`, `psr/container`) |
| `Platform\WordPress\*` | `Core\*`, PSR interfaces, WP functions/classes |
| `Platform\*` | **never** another `Platform\*` |
| `Shared\*` | stdlib + PSR only; **never** imported by `Core\*` (T1.11) |
| Tests | anything |

Forbidden in `Core/`: WP functions (`add_action`, `get_option`, `__()`, `$wpdb`),
superglobals (`$_SERVER`, `$_POST`, `$_GET`, `$_COOKIE`), `echo`/`print`, `die`/`exit`,
`@`-suppression, `date()`/`time()` (use `ClockInterface`), `random_bytes` in tests-unstable
paths (inject `RandomInterface`), `file_get_contents`, `curl_*`, `error_log`.

## 4. Ports (contracts)

Keep every interface **1–3 methods** (ISP). Return typed results, never `mixed`.

```php
namespace AntiSpam\Core\Contract;

interface DetectorInterface {
    public function key(): DetectorKey;              // stable id for logs/reports
    public function supports(SubmissionKind $kind): bool;
    public function inspect(Submission $submission, Context $context): Detection;
}

interface PipelineInterface {
    /** @param iterable<DetectorInterface> $detectors */
    public static function withDetectors(iterable $detectors): self;
    public function process(Submission $submission, Context $context): Decision;
}

interface ReputationProviderInterface {
    public function hashCode(): string;              // cache-key identity of the provider
    public function lookup(IpAddress $ip, EmailAddress $email): Result; // Result<ReputationRecord>
}

interface RateLimiterInterface {
    public function consume(RateLimitKey $key, RateLimitPolicy $policy): RateLimitResult;
}

interface DatasetProviderInterface {
    public function version(DatasetId $id): DatasetVersion;
    public function has(DatasetId $id, Subject $subject): bool;
    /** @return iterable<string> */
    public function entries(DatasetId $id): iterable;
}

interface SettingsRepositoryInterface {
    public function get(SettingKey $key): SettingValue;   // always returns a default, never null
    public function set(SettingKey $key, SettingValue $value): void;
    public function revision(): int;                      // bumps on write → cache invalidation
}

interface SuppressionStoreInterface {                     // allow/deny lists
    public function isSuppressed(Subject $subject, Context $context): bool;
    public function suppress(Subject $subject, Context $context, Reason $reason, ?ClockInterface $until = null): void;
}

interface MigrationInterface { public function version(): int; public function up(): void; public function down(): void; }
interface PrivacyExporterInterface { /** @return array<string,mixed> */ public function export(string $email): array; }
interface PrivacyEraserInterface  { public function erase(string $email): int; }
interface EventDispatcherInterface { public function dispatch(DomainEvent $event): void; }
interface TranslatorInterface { public function t(string $key, array $args = []): string; }
```

Reuse PSR instead of inventing: `Psr\Log\LoggerInterface` (PSR-3), `Psr\SimpleCache\CacheInterface`
(PSR-16, wrapped as `Core\Contract\CacheInterface extends Psr\SimpleCache\CacheInterface`),
`Psr\Clock\ClockInterface` (PSR-20), `Psr\Http\Client\ClientInterface` (PSR-18),
`Psr\Container\ContainerInterface` (PSR-11).

## 5. Domain (immutable, no setters, no public props)

```php
final class IpAddress      { public static function fromString(string $raw): self; public function anonymized(): self; public function hash(string $salt): string; public function isPrivate(): bool; public function __toString(): string; }
final class EmailAddress   { public static function fromString(string $raw): self; public function domain(): string; public function normalized(): string; }
final class UserAgent      { public static function fromString(?string $raw): self; public function isBotLike(): bool; public function fingerprint(): string; }
final class Submission     { /* readonly: SubmissionId, SubmissionKind, ?IpAddress, ?EmailAddress, UserAgent, Content, array $meta, DateTimeImmutable */ }
final class Context        { /* readonly: siteId, isAdmin, locale, requestId, ClockInterface, TranslatorInterface */ }
final class Detection      { /* readonly: DetectorKey, int $weight (0..100), Reason, array $evidence */ }
final class Score          { public function value(): int; public function add(Detection $d): self; /** @return list<Detection> */ public function components(): array; }
final class Decision       { public function action(): Action; public function score(): Score; /** @return list<Reason> */ public function reasons(): array; public function isBlocking(): bool; }

enum SubmissionKind: string { case Comment='comment'; case Registration='registration'; case Checkout='checkout'; case ContactForm='contact_form'; case Api='api'; }
enum Action: string        { case Allow='allow'; case Challenge='challenge'; case Review='review'; case Block='block'; }
enum Reason: string        { case Honeypot='honeypot'; case TooFast='too_fast'; case DisposableEmail='disposable_email'; case TorExit='tor_exit'; case DatacenterAsn='datacenter_asn'; case RateLimited='rate_limited'; case KeywordScore='keyword_score'; case Reputation='reputation'; case Suppressed='suppressed'; case ProviderDegraded='provider_degraded'; }
enum FailMode: string      { case FailOpen='fail_open'; case FailClosed='fail_closed'; }  // default: FailOpen
```

Rules: `final` everywhere unless designed for extension (then `abstract` + template method,
declared in DECISIONS); `readonly` for value objects; enums instead of string constants;
no `null` in public returns where a Null Object fits; no getters named `getX()` for
trivial data in VOs (use `x()`), but repositories/storages use explicit verbs.

## 6. Engine composition (patterns, and where each is used)

| Pattern | Used for | Rule |
| --- | --- | --- |
| Strategy | each `DetectorInterface` impl | one signal per detector, ≤120 LOC, pure |
| Chain of Responsibility | `Pipeline` ordering + short-circuit on `Block` | order by `cost` asc, then `weight` desc |
| Decorator | `CachingReputationProvider`, `LoggingDetector`, `TimedDetector`, `FallbackProvider` | decorators implement the same interface |
| Null Object | `NullLogger`, `NullReputationProvider`, `NullCache` (tests/lite mode) | never `if ($logger !== null)` |
| Factory + Registry | `DetectorRegistry`, `PlatformBootstrap::create()` | registry keyed by `DetectorKey`, no service locator in Core |
| Composite | `ChainedReputationProvider` (local → user-key → cloud) | first non-`Err` wins, budget-aware |
| Result object | every fallible Core call | no exceptions for expected failures |
| Repository | `SuppressionStore`, `SettingsRepository` | adapters hide `$wpdb`/options |
| Anti-corruption layer | `Platform/WordPress/Adapter/*` | WP types never leak past the boundary |

SOLID, concretely: **SRP** = one detector/one adapter per concern; **OCP** = new signal
= new detector class, no pipeline edit; **LSP** = `tests/Contract` runs the same suite
against every adapter; **ISP** = 1–3 methods per port; **DIP** = Core depends only on
ports, wired by the platform bootstrap.

## 7. Error policy

1. Expected failures → `Result::ok()/err(ReasonCode, string $detail)`. Never throw across a port.
2. Infrastructure throws (WP `WP_Error`, PDO, HTTP) → caught **in the adapter**, converted to `Err`.
3. `FailMode` is a setting; default `fail_open` (spam passes, event logged, counter bumped,
   `ProviderDegraded` reason recorded). Never block a paying customer's checkout because our
   cloud is down.
4. Every degradation is observable: `EventDispatcher` → structured log + counter, no PII.
5. Time budget: pipeline target **≤20 ms p95**; each port call gets `Timeout` from settings
   (default 800 ms); `CircuitBreaker` (5 fails / 60 s → open 300 s) wraps every remote port.
6. No `@`, no silent `catch (\Throwable $e) {}` — empty catch is a CI failure (`tests/Arch`).

## 8. Performance & observability budgets

| Budget | Limit | Gate |
| --- | --- | --- |
| Scoring, warm cache | p95 ≤ 5 ms | `composer bench:scoring` |
| Scoring + 1 remote lookup | p95 ≤ 250 ms | `composer bench:remote` |
| Memory delta per submission | ≤ 2 MB | `composer bench:memory` |
| DB queries per submission | ≤ 5 (measured 1–5) | `tests/Integration/QueryBudgetTest.php` counts them around the guard |
| Dataset cold load | ≤ 80 ms | `composer bench:dataset` |
| Bundled plugin size | ≤ 3 MB | release check |

Observability: one `DomainEvent` per decision (`DecisionMade`), fields = detector keys,
score, action, site hash — **no IP/email/content**. Opt-in debug log keeps raw evidence
for 24 h locally, off by default.

## 9. Platform adapter rules (WordPress)

See REASONIX.md §WordPress specifics (binding). Adapter-only extras:
`PlatformBootstrap` registers on `plugins_loaded`; every entry point is a thin controller
(`validate → sanitize → Core call → escape → respond`); no business logic in hooks;
`uninstall.php` deletes options/tables/cron/transients only; network-activation creates
tables per site via `MigrationInterface`; REST controllers extend `WP_REST_Controller`.

## 10. Enforcement (every rule above has a test)

| Rule | Test |
| --- | --- |
| No WP symbols in Core | `tests/Arch/CorePurityTest.php` |
| Import direction | `tests/Arch/LayerDependencyTest.php` |
| Contract↔adapter completeness | `tests/Arch/ContractImplementationTest.php` |
| All classes `final` or abstract | `tests/Arch/FinalityTest.php` |
| No empty catch / no `@` / no `exit` | `tests/Arch/ErrorHandlingTest.php` |
| No superglobals outside WP adapter | `tests/Arch/SuperglobalTest.php` |
| Ports ≤ 3 methods | `tests/Arch/InterfaceSizeTest.php` |
| Core ↛ Shared infrastructure | `tests/Arch/LayerDependencyTest.php` (T1.11) |
| Static analysis | `composer stan` (PHPStan level 9 + strict-rules + phpstan-deprecation-rules) |
| WP coding standards | `composer lint` (WPCS) |

`composer ci:arch` runs arch + stan + lint: it is the gate for **every** stage from S1 on.
