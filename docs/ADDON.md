# Add-on plugin (`pro/`) — what it owns, and the two hooks it needs

Рішення: ADR-084 (шов і пакет), ADR-085 (`custom_lists`), ADR-086 (`log_retention_extended`), ADR-087 (`suppression_workflow` + `log_analytics`), ADR-088 (`pow_challenge` + `woo_order_scoring`). Навіщо взагалі: `docs/CODE-PROTECTION.md` §L1.

## Що де лежить

| | `src/` (безкоштовний, каталог WP.org) | `pro/` (add-on, власний магазин) |
| --- | --- | --- |
| Рядки тарифів | — | `AntiSpam\Pro\PlanTable` |
| Ліцензійний ключ | назви опцій: `Support\LicenseOptions` | `AntiSpam\Pro\WpLicenseProvider` |
| Тріал 14 днів | — | `AntiSpam\Pro\TrialPolicy` |
| Екран ліцензії | слот `antispam_settings_paid_section` | `AntiSpam\Pro\LicenseSection` |
| Списки сайту (`custom_lists`) | фільтри `antispam_custom_list`, `antispam_detectors` | store, політика, екран, хендлер, міграція |
| Таблиця `antispam_lists` | не створює й не дропає | `CustomListsTable` + власний `uninstall.php` |
| Стеля журналу (`log_retention_extended`) | фільтр `antispam_retention_days` (30 днів, затиснуто) | `AntiSpam\Pro\RetentionCeiling` → 365 |
| CSV-експорт журналу | — | `ExportHandler` + `ExportSection` |
| Зведення журналу (`log_analytics`) | хук `antispam_decision_log_section` | `Pro\DecisionLogSection` |
| «Ніколи не чіпати» (`suppression_workflow`) | фільтр `antispam_decision_log_row_actions` | `SuppressHandler::row()` |
| Челендж (`pow_challenge`) | фільтр `antispam_challenge_verifier` | `PowChallenge` + `assets/pow.js` |
| Складання замовлень (`woo_order_scoring`) | — (add-on вішає хук WooCommerce сам) | `OrderScoringListener`, `OrderScorer`, `OrderFacts` |
| Ключ вендора, шляхи відкликань | `Support\VendorKey` | читає їх |
| Гейти фіч (`PlanMatrix`) | є, питають registry | оголошують рядки |

Каталог-артефакт збирається **без** `pro/` (`bin/build-package.sh --edition=free`, типово), тому в
ньому немає ні рядка тарифу, ні поля ключа, ні замкненої фічі — вимога Guideline 5.

## Шов у Core

`Core\Support\EntitlementRegistry` — статичний реєстр, бо Core не має права кликати `apply_filters`,
а `new PlanMatrix()` викликається з десятка місць:

```php
EntitlementRegistry::declareRows( array( 'solo' => array( Feature::CustomLists ) ) );
EntitlementRegistry::declareProvider( new MyProvider() );   // LicenseProviderInterface
EntitlementRegistry::reset();                               // деактивація, тести
```

Стан за замовчуванням — порожня таблиця + `NullLicenseProvider`. Це і є `.org`-збірка: ніщо не
продається, жоден гейт не спрацьовує, жодного `if` для цього не потрібно. Криве оголошення
(невідомий план, не-`Feature`, дублікат) відкидається — помилка в add-on продає **менше**, не більше.

## Два хуки екрана налаштувань

| Хук | Коли | Що робить add-on |
| --- | --- | --- |
| `antispam_settings_paid_section` (константа `SettingsPage::PAID_SECTION_HOOK`) | всередині форми, після основної таблиці | малює поле ключа, стан тарифу, бюджет сайтів, тріал |
| `antispam_settings_saved` (константа `SettingsPage::SAVED_HOOK`) | з `sanitize()`, з сирим масивом `$raw` | стартує тріал, переплановує cron датасетів |
| `antispam_custom_list` | під час складання пайплайна | повертає `WpCustomListStore` (платний план) або `NullCustomList` |
| `antispam_detectors` | там же | додає `CustomListDetector` до п'яти безкоштовних |
| `antispam_retention_days` | коли безкоштовний плагін рахує вікно журналу | повертає 365 на платному тарифі, 30 інакше |
| `antispam_decision_log_section` / `antispam_decision_log_footer` | екран журналу, над і під таблицею | зведення, нотіс, підказка |
| `antispam_decision_log_row_actions` | на кожен рядок журналу | форма «ніколи не чіпати» для рядків із субʼєктом |
| `antispam_challenge_verifier` | коли безкоштовний плагін збирає гвардів | `PowChallenge` (порт `ChallengeVerifierInterface`) або `null` |

Колонку дій безкоштовний екран показує лише тоді, коли хоч один рядок відповів — інакше в каталог-збірці
був би порожній стовпець. Фрагменти чужого коду проходять `wp_kses_post` на виводі.

Фільтри отримують значення за замовчуванням (`null` / список безкоштовних детекторів) і **не**
довіряють йому: усе, що не є `CustomListInterface`/`DetectorInterface`, відкидається — зламаний
add-on продає менше, не більше.

Своє поле add-on реєструє сам — `register_setting( SettingsPage::GROUP, … )` — у тій самій групі, тому
nonce і `manage_options` перевіряє `options.php` один раз для всієї форми. Безкоштовний плагін не знає
назв платних опцій, окрім `Support\LicenseOptions` (щоб `uninstall` прибирав ключ за собою).

## Порядок завантаження

`Boot::register()` висить на `plugins_loaded` з пріоритетом **1**, а `PlatformBootstrap::register()`
— на 10. Це не косметика: безкоштовний плагін читає registry під час проведення гейтів, і рядок,
оголошений пізніше, був би фічею, яка «є», але не працює.

## Збірка

```bash
bin/build-package.sh                     # dist/lean-antispam-<version>.zip, без pro/
bin/build-package.sh --edition=pro       # dist/lean-antispam-pro-<version>.zip, тека lean-antispam-pro/
```

`--edition=org` — застарілий псевдонім `free`; `full` більше не існує (немає архіву, що містить обидві
половини). `release:check` перевіряє обидва артефакти, якщо вони є в `dist/`.

## Власні активи

`pro/assets/pow.js` — один ванільний файл, який вантажиться з `plugin_dir_url(ANTISPAM_PRO_FILE)`.
Каталог-артефакт не містить ні файлу, ні виклику `wp_enqueue_script`: без add-on челендж не існує.

## Власна схема БД

`Boot::SCHEMA_OPTION` (`antispam_pro_schema_version`) — окрема версія, тому `MigrationRunner`
сконструйований з 4-м аргументом. Назви таблиць ті самі, що в 1.2, отже апгрейд нічого не переносить;
`dbDelta` ідемпотентний. `pro/uninstall.php` дропає лише свою таблицю — і не залежить від класів
безкоштовного плагіна, бо під час видалення WordPress не завантажує інші плагіни.

## Чого тут свідомо немає

- **Обфускації** — заборонена Guideline 4 і власною ліцензією GPL.
- **Phone-home** — ключ перевіряється офлайн (`Shared\SignedLicenseKey`), відкликання приїжджають
  підписаним списком разом із датасетами (ADR-074).
- **Власного текстового домену** — рядки беруться з POT безкоштовного плагіна, щоб не тримати два
  переклади там, де екран один.
