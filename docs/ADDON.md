# Add-on plugin (`pro/`) — what it owns, and the hooks it needs

Decision: ADR-084 (seam and package), ADR-085 (`custom_lists`), ADR-086 (`log_retention_extended`),
ADR-087 (`suppression_workflow` + `log_analytics`), ADR-088 (`pow_challenge` + `woo_order_scoring`).

## What lives where

| | `src/` (free, the WordPress.org directory) | `pro/` (add-on, our own store) |
| --- | --- | --- |
| Plan rows | — | `AntiSpam\Pro\PlanTable` |
| Licence key | option names: `Support\LicenseOptions` | `AntiSpam\Pro\WpLicenseProvider` |
| 14-day trial | — | `AntiSpam\Pro\TrialPolicy` |
| Licence screen | the `antispam_settings_paid_section` slot | `AntiSpam\Pro\LicenseSection` |
| Site lists (`custom_lists`) | `antispam_custom_list`, `antispam_detectors` filters | store, policy, screen, handler, migration |
| The `antispam_lists` table | neither creates nor drops it | `CustomListsTable` + its own `uninstall.php` |
| Log retention ceiling (`log_retention_extended`) | `antispam_retention_days` filter (30 days, clamped) | `AntiSpam\Pro\RetentionCeiling` → 365 |
| Log CSV export | — | `ExportHandler` + `ExportSection` |
| Log summary (`log_analytics`) | the `antispam_decision_log_section` hook | `Pro\DecisionLogSection` |
| "Never touch" (`suppression_workflow`) | `antispam_decision_log_row_actions` filter | `SuppressHandler::row()` |
| Challenge (`pow_challenge`) | `antispam_challenge_verifier` filter | `PowChallenge` + `assets/pow.js` |
| Order scoring (`woo_order_scoring`) | — (the add-on hooks WooCommerce itself) | `OrderScoringListener`, `OrderScorer`, `OrderFacts` |
| Vendor key, revocation paths | `Support\VendorKey` | reads them |
| Feature gates (`PlanMatrix`) | present, they ask the registry | declare the rows |

The directory artifact is built **without** `pro/` (`bin/build-package.sh --edition=free`, the
default), so it carries no plan row, no key field and no locked feature — Guideline 5.

## The seam in Core

`Core\Support\EntitlementRegistry` is a static registry, because Core is not allowed to call
`apply_filters`, and `new PlanMatrix()` is called from a dozen places:

```php
EntitlementRegistry::declareRows( array( 'solo' => array( Feature::CustomLists ) ) );
EntitlementRegistry::declareProvider( new MyProvider() );   // LicenseProviderInterface
EntitlementRegistry::reset();                               // deactivation, tests
```

The default state is an empty table plus `NullLicenseProvider`. That *is* the `.org` build: nothing is
sold, no gate fires, and no `if` is needed for it. A malformed declaration (unknown plan, not a
`Feature`, a duplicate) is rejected — a bug in the add-on sells **less**, never more.

## The settings-screen hooks

| Hook | When | What the add-on does |
| --- | --- | --- |
| `antispam_settings_paid_section` (constant `SettingsPage::PAID_SECTION_HOOK`) | inside the form, after the main table | renders the key field, the plan state, the site budget, the trial |
| `antispam_settings_saved` (constant `SettingsPage::SAVED_HOOK`) | from `sanitize()`, with the raw `$raw` array | starts the trial, reschedules the dataset cron |
| `antispam_custom_list` | while the pipeline is assembled | returns `WpCustomListStore` (paid plan) or `NullCustomList` |
| `antispam_detectors` | there too | adds `CustomListDetector` to the five free ones |
| `antispam_retention_days` | when the free plugin computes the log window | returns 365 on a paid plan, 30 otherwise |
| `antispam_decision_log_section` / `antispam_decision_log_footer` | the log screen, above and below the table | summary, notice, hint |
| `antispam_decision_log_row_actions` | for every log row | the "never touch" form for rows that carry a subject |
| `antispam_challenge_verifier` | when the free plugin collects the guards | `PowChallenge` (a `ChallengeVerifierInterface` port) or `null` |

The free screen shows the actions column only when at least one row answered — otherwise the
directory build would carry an empty column. Fragments of foreign code go through `wp_kses_post` on
output.

The filters receive a default value (`null` / the list of free detectors) and **do not** trust it:
anything that is not a `CustomListInterface`/`DetectorInterface` is rejected — a broken add-on sells
less, never more.

The add-on registers its own field — `register_setting( SettingsPage::GROUP, … )` — in the same
group, so the nonce and `manage_options` are checked once by `options.php` for the whole form. The
free plugin does not know the paid option names, except `Support\LicenseOptions` (so that `uninstall`
removes the key behind itself).

## Load order

`Boot::register()` hangs on `plugins_loaded` with priority **1**, while `PlatformBootstrap::register()`
hangs on 10. This is not cosmetic: the free plugin reads the registry while evaluating gates, and a
row declared later would be a feature that "is there" but does not work.

## Build

```bash
bin/build-package.sh                     # dist/lean-antispam-<version>.zip, without pro/
bin/build-package.sh --edition=pro       # dist/lean-antispam-pro-<version>.zip, the lean-antispam-pro/ folder
```

`--edition=org` is a legacy alias for `free`; `full` no longer exists (there is no zip holding both
halves). `release:check` verifies both artifacts when they are present in `dist/`.

## Its own assets

`pro/assets/pow.js` — a single vanilla file loaded from `plugin_dir_url(ANTISPAM_PRO_FILE)`. The
directory artifact carries neither the file nor the `wp_enqueue_script` call: without the add-on the
challenge does not exist.

## Its own database schema

`Boot::SCHEMA_OPTION` (`antispam_pro_schema_version`) — a separate version, which is why
`MigrationRunner` is constructed with a 4th argument. The table names are the same as in 1.2, so an
upgrade moves nothing; `dbDelta` is idempotent. `pro/uninstall.php` drops only its own table — and
does not depend on the free plugin's classes, because during uninstall WordPress does not load other
plugins.

## What is deliberately absent

- **Obfuscation** — forbidden by Guideline 4 and by our own GPL licence.
- **Phone-home** — the key is verified offline (`Shared\SignedLicenseKey`); revocations arrive as a
  signed list alongside the datasets (ADR-074).
- **A text domain of its own** — the strings come from the free plugin's POT, so that two translations
  are not kept where the screen is one.
