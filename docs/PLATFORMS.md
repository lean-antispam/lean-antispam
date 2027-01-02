# PLATFORMS — how the same Core runs outside WordPress

The engine has no platform code in it: `src/Core/` talks to ports only (ADR-003). A platform is one
folder under `src/Platform/<Name>/` that implements those ports, and `tests/Contract/` proves each
adapter behaves like the others (LSP, `docs/TESTING.md` T5). Adding a platform means adding a folder —
`src/Core/` is not edited, and `tests/Arch/LayerDependencyTest` fails the build if it is.

| Platform | Folder | Gate |
| --- | --- | --- |
| WordPress (plugin, WooCommerce HPOS, 5 form plugins) | `src/Platform/WordPress/` | `composer test:int` + `npm run e2e` |
| Standalone (any PHP 8.1+ host) | `src/Platform/Standalone/` | `phpunit --testsuite=contract --group=standalone` |

## Standalone in 12 lines

```php
use AntiSpam\Core\Contract\PipelineInterface;
use AntiSpam\Core\Domain\Content;
use AntiSpam\Core\Domain\Submission;
use AntiSpam\Platform\Standalone\StandaloneBootstrap;

$bootstrap = StandaloneBootstrap::create(
    salt: getenv( 'ANTISPAM_SALT' ),            // required: subjects and limiter keys are hashed with it
    settingsPath: __DIR__ . '/var/antispam.json',
    cache: $psr16Cache,                          // optional; default is per-process memory
    logger: $psr3Logger                          // optional; receives the same events as WordPress hooks
);

$decision = $bootstrap->pipeline()->process( $submission, $context );

if ( $decision->action()->isBlocking() ) {
    // reject, log or queue for review — the platform decides, the engine only scores
}
```

## What the bootstrap binds

`StandaloneBootstrap::create()` returns a PSR-11 container with every port bound, so a host never
wires Core by hand:

| Port | Standalone default | Note |
| --- | --- | --- |
| `SettingsRepositoryInterface` | `Adapter\StandaloneSettingsRepository` | one JSON file, atomic `rename()`, monotonic `revision()` |
| `RateLimiterInterface` | `Adapter\StandaloneRateLimiter` | bucket state in the injected PSR-16 cache |
| `SuppressionStoreInterface` | `Adapter\StandaloneSuppressionStore` | salted HMAC keys only, expiry checked on read |
| `EventDispatcherInterface` | `Adapter\StandaloneEventDispatcher` | bounded buffer + optional PSR-3 sink |
| `TranslatorInterface` | `Adapter\StandaloneTranslator` | injected key map, falls back to the key |
| `ReputationProviderInterface` | `Adapter\StandaloneReputationProvider` | answers "not configured", makes no call (ADR-004) |
| `TelemetryInterface` | `Adapter\StandaloneTelemetry` | off; a host that wants counters implements the port |
| `MigrationInterface` | `Adapter\StandaloneMigration` | explicit no-op — there is no schema to migrate |

Scope of the limit equals scope of the cache you inject: a per-process cache limits one process, a
shared Redis limits the cluster. Nothing is stored about a subject except its hashed key.

## Datasets

The bootstrap reuses the bundled, hash-pinned datasets (`datasets/*.json` + `manifest.json`) resolved
from the package root. A host that ships them elsewhere should instantiate
`Shared\JsonDatasetProvider` itself instead of using the convenience bootstrap.

## Licensing (paid plans)

A licence is a key the site owner pastes in, not an account: `LA1.<payload>.<signature>`, where the
payload names the plan, the site budget and the expiry, and the signature is Ed25519 over the encoded
payload. Verification is local (`Shared\SignedLicenseKey`) — nothing is sent anywhere, and the plugin
ships only the vendor **public** key (`ANTISPAM_LICENSE_PUBLIC_KEY` in a build, or the
`licensePublicKey` argument on a standalone host).

| Situation | Result |
| --- | --- |
| no key | `Free` + `Missing` — a normal state, never an error |
| valid, unexpired | the plan it names, `Active` |
| expired | plan still shown, `effectivePlan()` = Free, so paid features are gone and detection is untouched |
| forged / foreign signature / unknown plan / bad expiry | `Invalid` + Free (fail closed) |
| Ed25519 unavailable (`sodium` missing) | `Invalid` — nothing can be trusted, nothing is unlocked |

Feature gates call `PlanMatrix::allows( $entitlement, $feature )` and never read `plan()`, so the
degrade rule cannot be bypassed by a caller. `Free` sells no `Feature` at all: what 1.2 ships stays
free (ADR-062).

## Node/TypeScript façade

`adapters/node/` carries the shapes a Node host needs to act on a decision: the enum values, frozen,
generated from `src/Core/Domain` (`php bin/node-types.php`), plus `parseDecision()` / `isAction()` /
`isReason()` in plain ESM with **no dependencies and no build step** (ADR-093). The mirror is compared
byte for byte in `composer ci` (`tests/Unit/NodeTypesTest.php`), so a reason renamed in PHP cannot keep
working under its old name outside PHP; `npm run typecheck` covers the declarations.

```js
import { parseDecision } from './adapters/node/index.mjs';

const decision = parseDecision( JSON.parse( engineOutput ) ); // throws on an unknown action
if ( decision.blocking ) { /* only `block` stops a submission */ }
```

## Hosted API (S9)

`hosted/` wraps this very bootstrap in HTTP (`POST /v1/score`, `GET /v1/health`, HMAC-SHA256 signature,
idempotency, per-key quota, OpenAPI) — see `docs/HOSTED-API.md` and ADR-246. The parity test proves the
answer equals the local pipeline's; the service is its own deployment and never ships in the plugin.

Still open: per-volume billing/pricing (product decision), the k6 scenario (p95 ≤ 20 ms on a batch of
10, ≤ 80 ms @ 200 rps), and the Node HTTP client in `adapters/node/`.
