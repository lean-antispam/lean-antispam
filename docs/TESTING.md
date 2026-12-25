# TESTING — повна матриця (стійкість, безпека, продуктивність)

План для двох артефактів (Free-збірка для WP.org і платний add-on) — окремо: `docs/TESTING-FREE-PAID.md`
(`FR-*`, `PR-*`, matrix гейтів фіч, сценарії, ручні чеклісти, прогалини).

Кожен рівень має **ID** (`T0`…`T15`), команду-гейт і те, що він доводить. Жоден рівень не
«на майбутнє»: якщо рядок у таблиці є, він або зелений, або це блокер релізу.

## 0. Піраміда й бюджети часу

| Рівень | Інструмент | Швидкість | Де живе | Обов'язковість |
| --- | --- | --- | --- | --- |
| T0–T1 статика/архітектура | PHPStan 9, WPCS, arch-tests | <20 с | кожен PR | блокер (**зелено**) |
| T2 unit | PHPUnit 11 | <5 с | кожен PR | блокер |
| T3 property | innocent/eris | <10 с | PR (Core зміни) | блокер |
| T4 golden corpus | PHPUnit + fixtures | <30 с | PR | блокер при зміні детекторів |
| T5 contract | PHPUnit (shared suite) | <15 с | PR | блокер |
| T6 integration | WP test suite + реальні MariaDB/WP (без Docker) | 1–3 хв | PR | блокер |
| T7 e2e | Playwright | 2–3 хв | PR (smoke), nightly (full) | блокер smoke |
| T8 security | PHPUnit + Playwright + scanners | 3–5 хв | PR + nightly | блокер |
| T9 chaos/resilience | PHPUnit + toxiproxy/fault shim | 1–2 хв | nightly | блокер релізу |
| T10 perf/load | PHPBench + k6 | 2–10 хв | nightly | блокер релізу |
| T11 mutation | Infection | 10–20 хв | nightly | блокер релізу |
| T12 матриця сумісності | GitHub Actions matrix | 20–40 хв | nightly | блокер релізу |
| T13 i18n · T14 privacy · T15 release | скрипти | <2 хв | PR / реліз | блокер |

Цілі: PR-конвеєр ≤ 6 хв · nightly ≤ 45 хв · flaky-карантин ≤ 48 год (далі — фікс або видалення).

## T0 — Статичний аналіз
`composer ci:static`
- PHPStan **level 9** + `strict-rules` + `deprecation-rules` + `bleedingEdge`, `baseline` заборонений для `src/Core`.
- WPCS (`WordPress-Extra`, `WordPress-Docs`) на `src/` + `lean-antispam.php`; `PHPCompatibilityWP` на min PHP 8.1.
- `composer validate --strict`, `composer audit`, `composer-require-checker` (нема фантомних залежностей).
- JS: `tsc --noEmit` (якщо є TS), `node --check` для білдів, ESLint.
- `wp plugin check <slug> --format=table` — 0 errors, 0 warnings на релізі (T15).

## T1 — Архітектурні тести (те, що робить «правила ООП» механічними)
`composer ci:arch`
| ID | Перевірка |
| --- | --- |
| T1.1 | `Core/` не містить WP-символів (`add_action`, `get_option`, `$wpdb`, `__`, `esc_*`) |
| T1.2 | напрямки імпортів за таблицею §3 ARCHITECTURE (Core ↛ Platform, Platform ↛ Platform) |
| T1.3 | кожен `Core\Contract\*` має ≥1 реалізацію в кожному активному адаптері |
| T1.4 | усі класи `final`, `abstract` або `interface` (без «випадкового» успадкування) |
| T1.5 | відсутність порожніх `catch`, `@`, `exit`/`die`, `echo`, `var_dump`, `error_log` |
| T1.6 | суперглобальні змінні лише в `Platform/WordPress/Adapter/` |
| T1.7 | інтерфейси ≤3 методів; публічні методи мають return-type і docblock з `@param` |
| T1.8 | `readonly`/`final` для VO; у VO немає сетерів і public-властивостей |
| T1.9 | сигнатури портів збігаються зі snapshot (`tests/Arch/contracts.snapshot.json`) — зміна порту = свідомий diff |
| T1.10 | жодного `rand()`/`time()`/`date()` у `Core/` (лише `ClockInterface`/`RandomInterface`) |
| T1.11 | `Core/` не імпортує `src/Shared/` (інфраструктуру підставляє bootstrap через порти) |

## T2 — Unit (чистий PHP, без WP)
`composer test:unit` · покриття: `composer test:coverage` · ціль `Core` ≥ 90 % (факт на S1: **97,7 %**, 424/434)

> Пастка: анотація `@coversNothing` у тест-класі змушує PHPUnit **виключити** код із покриття — звіт показує 0 %.
> У цьому репо `@coversNothing` заборонено; покриття рахується для всього `src/` (див. `phpunit.xml` `<source>`).
- VO: валідація/нормалізація `IpAddress` (v4, v6, mapped, зона, CMS), `EmailAddress` (IDN, `+tag`), `UserAgent`.
- `Pipeline`: порядок детекторів, коротке замикання по `Block`, порожній набір детекторів.
- `Score`/`DecisionPolicy`: пороги, конфігурація `Action` (allow/challenge/review/block), монотонність.
- `RateLimiter` (token bucket): вікно, переповнення, скидання, паралелізм (див. T9.11).
- `Result`: `map`/`unwrapOr`/`isErr`, композиція без винятків.
- `CircuitBreaker`: переходи closed→open→half-open, лічильники, таймаути (з `FrozenClock`).
- `SuppressionStore` (in-memory адаптер): allow/deny пріоритети, TTL.
- `DatasetReader`: парсинг, дублікати, порожній файл, BOM, великі рядки.

## T3 — Property-based
`composer test:property`
- `IpAddress::fromString(s)->__toString()` roundtrip; `hash()` детермінований і солезалежний.
- `EmailAddress::normalized()` ідемпотентна (f(f(x)) = f(x)).
- Монотонність: додавання `Detection` ніколи не знижує `Score`.
- `Score` завжди в `[0,100]` для будь-якої послідовності детекцій.
- `RuleCompiler` (якщо з'явиться DSL): compile ∘ parse = identity на валідних правилах.

## T4 — Golden corpus (регресія якості)
`composer test:corpus` · фікстури в `tests/Fixtures/corpus/*.jsonl` (без PII, з ліцензією)
- 5–10k розмічених семплів (spam/ham), по кожному `SubmissionKind`.
- Поточна реалізація: `tests/Corpus/Support/CorpusGenerator.php` — **синтетичний** детермінований корпус
  5 000 семплів (ADR-023). Він ловить регресії скорингу, але **не** доводить реальну точність:
  польові дані з'являться в S10.
- Snapshot скорингу: зміна score на >±3 пункти для >1 % корпусу = fail з diff-звітом.
- Бюджети якості: FP ≤ 0,5 % на ham, recall ≥ 95 % на spam (окремо для коментарів/чекауту).
- Per-detector precision/recall: детектор, що додає FP без приросту recall, не мержиться.
- Локалізація: окремі підкорпуси UA/RU/EN/ES/DE (спам-патерни мовно-залежні).

## T5 — Contract (LSP-доказ)
`composer test:contract`
Один набір тестів проганяється проти **кожного** адаптера: `InMemory*` (еталон),
`WordPress*`, майбутні `Standalone*`/`Node*`. Один і той самий сценарій → однакова
поведінка. Новий адаптер без зеленого контракту не існує.

## T5 — Contract (поточна реалізація)

`composer test:contract` · `tests/Contract/` — абстрактні контракти (`SettingsRepository`, `RateLimiter`)
запускаються проти **кожного** адаптера: `Wp*` (через Brain Monkey) і еталонного in-memory.
Контракт уже знайшов реальний дефект: `WpRateLimiter` відхиляв найперший запит, бо після reset вікна
локальні змінні не синхронізувались зі станом.

## T6 — Integration (реальний WordPress, реальна БД, без Docker)

`composer test:int` · `composer test:int:ms` · `tests/Integration/` · на WP 7.2 + MariaDB 10.11:
single-site **24 тести (3 skip) / 159 тверджень**, мережа **24 тести / 197 тверджень** (~1–2 с).

`bin/wp-tests-env.sh` збирає стенд із того, що вже є в репозиторії: PHP-тулчейн (`bin/dev-php.sh`),
MariaDB (`bin/dev-db.sh`), ядро WordPress, яке сервить E2E-стенд (`bin/e2e-env.sh`), плюс офіційну
тестову бібліотеку `wordpress-develop` — sparse-клон, тег підбирається під `$wp_version` ядра
(`7.2` → `7.2.0`), тому бібліотека й ядро завжди однієї версії. PHPUnit Polyfills качаються в
`$TMPDIR`, а не в `composer.json`: це тестова залежність, яку WordPress і так тягне з собою.

Стенд: `--setup` (ідемпотентно) · `--run` (setup + `phpunit --testsuite=integration`) ·
`--run --multisite` (та сама сюїта на мережі) · `--status`.
База — окрема `wordpress_tests` (мережа — `wordpress_tests_ms`) з префіксом `wptests_`, тому прогін
не може зачепити дані E2E-стенда; дві бази, а не одна, бо network-install пише додаткові таблиці.
CI: нога `integration` (ubuntu-24.04, без `services:` — MariaDB і WordPress ставляться скриптами),
обидва прогони підряд.

| ID | Тест | Що доводить |
| --- | --- | --- |
| T6.1 | активація створює таблиці | `dbDelta()` справді виконався: обидві таблиці, кожен індекс (`SHOW INDEX`) і кожна колонка — ті, що в міграції |
| T6.2 | версія схеми | `antispam_schema_version` = найвища версія міграції, а не кількість прогонів |
| T6.3 | повторний `migrate()` | 0 застосованих, дані на місці, схема не дрейфує |
| T6.4 | `rollback(1)` → `migrate()` | зникає лише таблиця скасованої міграції, решта й дані лишаються; повторна міграція повертає таблицю **з індексами** |
| T6.5 | `uninstall` | нуль слідів: таблиці, опції, cron-події та лічильники `antispam_rl_*` |
| T6.6 | новий сайт мережі | активація на мережі виконується один раз; кожен наступний сайт отримує **свої** таблиці через `maybeUpgrade()` на `plugins_loaded`, сусідні таблиці не чіпаються |
| T6.7 | ізоляція сайтів | рядок, записаний на сайті B, не видно на головному сайті — префікс `$wpdb` справді per-site |
| T6.8 | `uninstall()` на мережі | обхід `get_sites()`: таблиці, опції, cron і лічильники зникають на **кожному** сайті |
| T6.9 | реєстрація REST | обидва маршрути (`/summary`, `/suppressions`) існують, і в **кожного** обробника є викличний `permission_callback` — дефект, який юніт-тест класу побачити не може |
| T6.10 | права | анонім і subscriber → `403 antispam_forbidden` через справжній `rest_do_request` |
| T6.11 | валідація `args` | адмін отримує зведення, `days` за замовчуванням 30, `days=4000` → `400 rest_invalid_param` (не тихий клемп) |
| T6.12 | `POST`/`DELETE /suppressions` | придушення реально лягає рядком у таблицю; невалідна адреса й відсутній параметр → `400`, і після них у таблиці далі 1 рядок |
| T6.13 | ліміт мутацій | 20 придушень за хвилину проходять, 21-е → `429 antispam_rate_limited` з `retry_after` у 1..60 с — саме цей тест знайшов дефект лімітера (ADR-056) |
| T6.14 | розклад cron | активація ставить обидві події рівно по одній, другий `schedule()` нічого не додає (реальний `_get_cron_array()`, не мок) |
| T6.15 | деактивація | `unschedule()` знімає обидві події та lock-опції |
| T6.16 | lock | поки job тримає lock, `isRunning()` = true, а вкладений `run()` тієї самої події повертає `false`; після job лок звільнено |
| T6.17 | застарілий lock | лок, старший за TTL (900 с на `FrozenClock`), знімається, і job знову виконується — крах не блокує сайт назавжди |
| T6.18 | чистий коментар | `wp_new_comment()` → `comment_approved = 1` і жодного рядка в `decisions`: охорона не є стіною (саме цю властивість зламав би дефект ADR-056) |
| T6.19 | спам-коментар | одноразовий домен + спам-текст → `spam`, і в `decisions` рівно один рядок з `action = block` |
| T6.20 | придушений автор | адреса з `suppressions` проходить із тим самим спам-текстом (`1`, без запису рішення) — allow-шлях працює на реальній таблиці |
| T6.22 | кеш рішення на запит | те саме подання, застосоване вдруге в одному запиті: та сама відповідь і **0** запитів до БД (ADR-057) |
| T6.21 | бюджет запитів | `$wpdb->num_queries` між пріоритетами 1 і 999 хука `pre_comment_approved` (запити ядра поза вікном): allow 1–2, чистий 4, блок 5 → стеля 5 запінена тестом (було 2–7 і стеля 8). Вимірювання спростувало обіцянку «≤ 2 запити на подання» в ARCHITECTURE/perf-report — виправлено; причини зайвих запитів (подвійне застосування фільтра, `SHOW FULL COLUMNS` від `$wpdb->insert()`) — відкрита оптимізація в PLAN S6 |

Один **справжній дефект** плагіна знайдено саме тут: на INSERT-гілці `LAST_INSERT_ID()` повертає
`option_id`, а не лічильник, тому лімітер відмовляв найпершому запиту в кожному новому вікні
(T6.13, ADR-056).

Дві пастки, які коштували прогонів (обидві — середовища, не плагіна):
- `WP_UnitTestCase` переписує `CREATE/DROP TABLE` у `TEMPORARY`, а `dbDelta` створює **реальні**
  таблиці → `DROP TEMPORARY TABLE` по реальній таблиці — тихий no-op, і `rollback()`/`uninstall()`
  виглядали зламаними. Обидва фільтри знімаються в `WordPressTestCase::set_up()`; ізоляція —
  `reset_plugin_state()` до й після тесту, а не транзакція.
- `php -m | grep -q mysqli` під `pipefail` дає 141 (grep закриває пайп → SIGPIPE у php). Перевірка
  тепер через змінну, як і в ADR-052.

Тест бюджету підставляє `$_SERVER['REMOTE_ADDR']`: без адреси охорона не має ключа для лімітера й
міряла б коротший шлях, ніж продакшн. Фільтри-обгортки для підрахунку **мусять повертати `$approved`** —
`null` доходить до `wp_check_comment_data()` і WordPress сам вирішує «схвалено».

Коментарні тести вимикають **власні** правила WordPress (`comment_moderation`,
`comment_previously_approved`, `comment_max_links`, флуд-фільтр): інакше ядро відповідає першим і
`0`/`WP_Error` описує його налаштування, а не вердикт плагіна. Через `executionOrder=depends,defects`
тест, що впав минулого разу, біжить першим — тому кожен тест тут будує власний стан (пост, тексти,
`schema`), а не розраховує на порядок.

Multisite-режим вмикається лише `WP_MULTISITE=1` (його ставить `--multisite`): тести, які питають про
мережу, скіпаються на single-site прогоні, а не прикидаються зеленими.

Ще не покрито (відкрито): WooCommerce (HPOS on/off), плагіни форм (CF7/Fluent/Gravity/Elementor/
WPForms), лічильник запитів до БД на submission.

## T7 — E2E (Playwright)
`npm run e2e` · `npm run typecheck` · smoke на PR, повний на nightly

Стенд — `bin/e2e-env.sh`: MariaDB (без root) + WordPress + PHP built-in server, і жодного Docker.
Playwright піднімає його сам через `webServer` у `playwright.config.ts`, тому для людини єдина
команда — `npm run e2e`; `npm run env` лише готує стенд, `npm run env:stop` гасить сервер.
Плагін у стенді — **symlink на робоче дерево**, тож спеки завжди перевіряють поточний код, а не копію.
Адреса за замовчуванням `http://127.0.0.1:8088`, логін `admin / adminpass123` (перекривається
`E2E_PORT`, `E2E_ADMIN_USER`, `E2E_ADMIN_PASS`).

| ID | Тест | Що доводить |
| --- | --- | --- |
| T7.1 | a11y екрана налаштувань | axe (WCAG 2.1 A/AA) 0 порушень на екрані, який додає сам плагін |
| T7.2 | a11y сторінки логіна | те саме на точці входу |
| T7.3 | a11y форми коментаря | те саме на фронтенді — там, де користувач зустрічає плагін |
| T7.4 | skip link | перший Tab веде на `#wpbody-content`, а не в меню адмінки |
| T7.5 | досяжність контролів | кожен контрол форми дістається Tab-ом і має видимий індикатор фокуса |
| T7.6 | керування з клавіатури | select змінюється стрілками, форма зберігається Enter-ом, стан відновлюється |
| T7.7 | активація → перший блок | обіцянка readme.txt («activate → protection works, no configuration»): активація **через екран Плагінів**, анонімний коментар із одноразовим доменом лягає в Comments → Spam у межах бюджету 60 с |
| T7.9 | блок ліцензії: підпис і axe | поле ключа має доступне ім'я (`<label for>`), чекбокс trial теж, і весь екран проходить axe — нові контроли не ламають T7.1 |
| T7.10 | ключ у браузері | сміття в полі не зберігається і показує notice; валідний за формою ключ після збереження повертається як `********` (plaintext ніколи не їде назад); очищення поля видаляє ключ |
| T7.11 | trial у браузері | чекбокс стартує trial, після перезавантаження видно «Trial: Agency plan, N days left» і `dataset refresh: hourly`, чекбокс більше не показується |
| T7.8 | `debug.log` чистий | жодного рядка з `AntiSpam`/`lean-antispam`/`antispam_` після прогону (`WP_DEBUG_LOG` увімкнений у стенді) |

Стан (2026-12-10): **8/8 зелені** на WordPress 7.2 + MariaDB 10.11.14 + PHP 8.3, ~42 с
(T7.7 — 9,5 с від кліку «Activate» до рядка у Spam).
Виключення в axe — не вимкнені правила, а чужі елементи: `#wpadminbar` і `#adminmenuwrap` (хром
адмінки) та `.wp-block-navigation__container` (навігація теми Twenty Twenty-Five, ламає `list`).

Дві пастки стенда, які spec обходить навмисно: коментар із тим самим текстом WordPress удруге
відкидає («Duplicate comment»), тому текст унікальний на прогін; тіло коментаря в списку
рендериться двічі (excerpt + прихований повний текст), тому рядок шукається як
`#the-comment-list tr` з `hasText`, а не голим `text=`.

Ще не покрито (відкрито): сплив nonce на 25 год, експорт/імпорт правил, RTL-скріншот і локалі,
`aria-live` для повідомлень.

## T8 — Security
`composer test:security` · поточний стан: **49 тестів** (`tests/Security/`) — матриця прав, XSS-корпус,
SQL-гігієна, SSRF-корпус, секрети, REST-коди. `wp plugin check` у CI з WP-інсталом.
| ID | Тест |
| --- | --- |
| T8.1 | матриця прав: кожна дія × (subscriber/contributor/editor/admin/super-admin/мережа) — очікуваний `403`/`200` |
| T8.2 | nonce: відсутній, прострочений, повторне використання, інший user_id → відмова |
| T8.3 | CSRF: `GET` не змінює стан; усі мутації лише `POST`/`DELETE` з nonce |
| T8.4 | SQLi-корпус (`' OR 1=1`, union, `%_`, `\x00`) → усі запити через `prepare`, лог запитів без інтерполяції |
| T8.5 | XSS-корпус (onerror, `<svg/onload>`, `javascript:`, `</textarea>`, mutation XSS) на всіх виходах адмінки |
| T8.6 | SSRF-захист нашого HTTP-клієнта: приватні діапазони, `169.254.169.254`, `file://`, редиректи на internal → block |
| T8.7 | Path traversal у завантажувачі датасетів (`../`, абсолютні шляхи, symlink) |
| T8.8 | Секрети: ключі не потрапляють у REST/логи/експорт; `debug.log` без ключів (regex-скан) |
| T8.9 | Підробка заголовків: `X-Forwarded-For`/`CF-Connecting-IP` враховуються лише від довіреного проксі |
| T8.10 | IP-спуфінг через IPv6-mapped, `::ffff:`, зону (`%eth0`), нульовий байт |
| T8.11 | Timing-safe порівняння там, де є хеші/токени |
| T8.12 | Залежності: `composer audit` + OSV-скан у CI без high/critical |
| T8.13 | `uninstall` не лишає таблиць/опцій; повторне встановлення чисте |
| T8.14 | Rate-limit не обходиться зміною UA/заголовків (ключ = IP-хеш + дія) |

## T9 — Resilience / chaos (стійкість)
`composer test:chaos` · fault-shim + `FrozenClock`
| ID | Збій | Очікувана поведінка |
| --- | --- | --- |
| T9.1 | провайдер 500 | `FailOpen`, `ProviderDegraded` у лог, сторінка вантажиться (**покрито** `DegradedUpstreamTest`) |
| T9.2 | таймаут 800 мс | бюджет не перевищено, деградація зафіксована |
| T9.3 | DNS fail / TLS error | те саме, без retry-шторму (≤1 повтор) |
| T9.4 | битий/обрізаний JSON датасету | стара версія лишається, апдейт відкочується, є алерт (**покрито** `DatasetUpdaterTest`) |
| T9.5 | датасет без підпису/хеша | не застосовується (hash-pinned manifest) (**покрито**) |
| T9.6 | кеш недоступний/poisoned | повторний розрахунок, не падіння; чужі ключі не читаються |
| T9.7 | БД зникла / read-only | форма працює, черга/лог деградації |
| T9.8 | memory_limit / OOM | великі тіла обрізаються до ліміту (10 МБ), без фаталу |
| T9.9 | диск повний при записі логів | логи не блокують обробку запиту (**покрито** `SafeLogger` + `DegradedUpstreamTest`) |
| T9.10 | частковий запис у сховище | транзакційність або ідемпотентний повтор |
| T9.11 | 1000 одночасних з одного IP | rate-limit коректний без race (атомарний інкремент) (**покрито** `RateLimitBurstTest`) |
| T9.12 | clock skew назад/вперед | honeypot «too fast» не блокує легітимного користувача |
| T9.13 | cron overlap | lock не дає двом прогонам працювати одночасно (**покрито** `RevisionCacheAndCronTest`) |
| T9.14 | повторна відправка тієї ж форми (double submit) | не блокує користувача, рахується один раз |
| T9.15 | unicode/emoji/RTL/zero-width/base64 | стабільний скоринг, без винятків |
| T9.16 | порожній/гігантський заголовок, 1000 полів у формі | обрізання, без 500 |
| T9.17 | circuit breaker open | після cooldown — half-open проба, потім відновлення |
| T9.18 | одночасний апдейт датасету + запит | читач бачить або стару, або нову версію (atomic swap) (**покрито**) |

## T10 — Performance / load
`composer bench` · `k6 run tests/Perf/api.js`
- Скоринг warm: **p95 ≤ 5 мс**, cold ≤ 80 мс; детектор понад 2 мс — кандидат на кеш.
  Факт на S6 (`tests/Bench/factory.php`, 2 000 ітерацій): p50 0,023 мс · p95 **0,026 мс** · p99 0,039 мс · +0,04 МБ.
- Cold start із реальними датасетами: `php bin/bench-scoring.php --dataset` — медіана 5 раундів
  **32–36 мс**, найгірший раунд 48–80 мс (перший раунд платить ще й автозавантаження класів).
- Пам'ять: ≤ 2 МБ дельти на submission.
- Пропускна здатність: 1 000 submissions/s на одному ядрі (harness у `tests/Perf/`).
- Hosted API: p95 ≤ 80 мс, p99 ≤ 250 мс при 200 rps; rate-limit повертає `429` з `Retry-After`.
- Апдейт датасетів: ≤ 3 с на 100k доменів, без блокування запитів.
- Регрес >20 % проти baseline у `main` → fail (зберігаємо `bench-baseline.json`).

## T11 — Mutation & coverage
`composer test:mutation`
- Infection на `src/Core`: **MSI ≥ 70 %**, `Covered MSI ≥ 80 %` — ганяється `bin/mutation.sh`
  (PCOV-coverage + JUnit в один каталог, далі `infection --coverage … --skip-initial-tests`; без
  драйвера покриття крок чесно SKIP). Факт на S6: MSI **80,9 %**, covered MSI **81,9 %** (764/947 кілів).
- Пороги покриття: `Core` ≥ 90 %, `Platform/WordPress` ≥ 70 %, `PlatformBootstrap` ≥ 80 %.
- Зниження покриття в PR > 1 % — fail (diff-coverage).

## T12 — Матриця сумісності
``.github/workflows/matrix.yml` (нічний cron + workflow_dispatch); одну легу можна гнати локально — `bin/matrix-leg.sh --wp 6.4 --db mariadb`: 23 комбінації PHP×WP×{MySQL 8.0, MariaDB 10.11} + 4 SQLite-легі (drop-in `sqlite-database-integration`, без сервера БД)
- PHP **8.1 / 8.2 / 8.3 / 8.4** × WP **6.4 / 6.5 / latest** (min і max з `Requires PHP`/`Tested up to`).
- single-site / multisite / network-activated.
- MySQL 8.0 та MariaDB 10.11; SQLite-режим (якщо підтримуємо) — окремий job.
- WooCommerce: HPOS on/off; класичний і блоковий checkout.
- PHP 8.4: жодних deprecation-warnings у `debug.log` (assert на порожній лог).

## T13 — i18n / l10n
`composer test:i18n`
- `wp i18n make-pot` → `git diff --exit-code languages/*.pot` (POT свіжий).
- WPCS-сниф `WordPress.WP.I18n`: 0 hardcoded рядків, text domain == slug.
- Плюрали (`_n`) і плейсхолдери `sprintf` — тести на 3 мовах, включно з RTL.
- `load_plugin_textdomain` **не** викликається: WP вантажить переклади плагінів сам (WP.org + JIT-лоадер з 6.8), а з 4.6 функція discouraged (ADR-042, ловить `wp plugin check`); переклад не ламає екран налаштувань.

## T14 — Privacy / GDPR
`composer test:privacy` · **6 тестів**: export без адреси (лише хеш+кількість), eraser по обох таблицях,
реєстрація хуків, невалідний email не шукається.
- `wp_privacy_personal_data_exporters` / `erasers` зареєстровані й повертають реальні дані.
- Uninstall на живому WP (перевірено 2026-12-09, WP 6.4 + WP 7.2 multisite): після
  `wp plugin uninstall` не лишається ні таблиць (`wp_antispam_*`, на мережі — для кожного сайту),
  ні опцій (`antispam_settings`, `antispam_version`, `antispam_schema_version`), ні cron-подій.
- Retention purge: записи старші N днів видаляються (тест з `FrozenClock`).
- Логи без PII: regex-скан на IPv4/IPv6/email у тестовому прогоні → 0 збігів.
- Хеші: сіль per-site, не передбачувана; зміна солі не ламає існуючі записи (версія солі).
- DPA/Privacy-тексти в `readme.txt` відповідають фактичному коду (чекліст у DECISIONS).

## T15 — Release gates
`composer release:check`
1. `composer ci` (T0–T8) зелений + nightly (T9–T12) зелений на тому ж коміті.
2. `wp plugin check` — 0 errors / 0 warnings; `composer validate --strict`. Ганяється з `WP_PATH=<wp install>`,
   де плагін поставлено **з пакета** й активовано `plugin-check` (інакше крок чесно SKIP).
3. Версія: semver, `CHANGELOG.md`, `readme.txt` (`Stable tag`, `Tested up to`).
4. Пакет ≤ 3 МБ, без `vendor/`-сміття, `dist/` зібраний, `.pot` свіжий.
   Артефакт перевіряє сам `bin/build-package.sh` (бюджет розміру, `vendor/autoload.php`, відсутність
   dev-шляхів), а `composer release:check` повторює ці перевірки для наявного `dist/lean-antispam-<version>.*`.
5. Rollback: даунгрейд N→N-1 не ламає схему (міграції мають `down()`), тест на копії БД.
   Покриття: `MigrationRunnerTest::test_rollback_one_version_keeps_older_schema` і
   `MigrationsTest::test_downgrade_drops_only_the_newest_table`.
6. Тег + архів + SVN-дистрибуція; смоук на чистому WP-інстансі (docker) після публікації.
   Публікація — `bin/publish-svn.sh` (спершу `--dry-run`: він показує diff trunk/tags без коміту),
   пост-публікаційний смоук — `wp eval-file docs/examples/wp-smoke.php` на чистому сайті.

## Дані й фікстури
- Ніяких реальних IP/email: тільки синтетика та публічні корпуси з ліцензією (вказати в `tests/Fixtures/LICENSE.md`).
- Кожен корпус версіонований, з хешем; зміна корпусу — окремий PR з diff-звітом якості.
- `FrozenClock`, `FrozenRandom`, `InMemoryCache`, `SpyLogger` — обов'язкові для детермінізму.
- Заборонено `sleep()` у тестах: тільки ін'єкція часу.

## Відповідність етапам (PLAN.md)

| Stage | Обов'язкові рівні |
| --- | --- |
| S0 | T0, T1 (порожні), CI-скелет |
| S1 | T0, T1, T2 |
| S2 | + T3, T4 |
| S3 | + T5, T6, T7(smoke), T13 |
| S4 | + T6 (міграції), T9.4–T9.6, T9.18 |
| S5 | + T8, T14, T7(a11y) |
| S6 | + T9 (повністю), T10, T11 |
| S7 | + T12, T15 |
| S8 | + T8.8, T15 (ліцензування) |
| S9 | + T5 для нового адаптера, T10 (API-load) |
| S10 | + T4 (ML), T10, T11 підвищені пороги |
