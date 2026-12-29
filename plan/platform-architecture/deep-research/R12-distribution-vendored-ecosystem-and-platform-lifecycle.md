# R12. Декомпозиция `delivery`/`installer`, физическое вендорирование `extra/vendors/` и жизненный цикл платформы

## 1. Роль, цель и ключевые вопросы

Выполни самостоятельное глубокое исследование на русском языке с позиции Release/Platform-инженера и архитектора коммерческих self-hosted PHP-продуктов. Наша стратегия поставки **радикально изменилась**: никаких `AxiomaStudio`, никаких публикаций на Packagist, никаких CI-токенов для приватных пакетов — всё собирается через физическое вендорирование в `extra/vendors/` и скачивается установщиком с нашего сервера. Одновременно в `FlexCMS` разросся 128-файловый монолит `packages/delivery` рядом с дублирующим `installer/`. Реализацию не начинай.

- **A12-1.** Как разобрать текущий 128-файловый «мешок» **`packages/delivery`** (`Trust`, `Installation`, `Schema`, `Recovery`, `Release`) + отдельный **`installer/`** + **`profiles/`** на чистые, утилитарные, понятные пакеты/подсистемы с прозрачными именами и нулём дублирования?
- **A12-2.** Как выстроить безупречный инженерный и коммерческий конвейер для нашей модели поставки: **приватные репозитории с тегами → физическое клонирование/вендорирование в `corex/extra/vendors/` → встраивание `CoreX` + `Commerz` + `Themeply` в `flexcms/extra/` → загрузка установщиком с нашего сервера → атомарное обновление, диагностика и перенос живых клиентских сайтов**?

**Границы со смежными исследованиями.** `R01` утверждает имена в общей карте пакетов; `R03` — жизненный цикл модулей/расширений; `R06` — перенос магазина с Битрикса. В отличие от старого `DR-04` (который проектировал dev-only `extra/vendors` под Packagist/dist-архивы), здесь проектируется **новая стратегия физического вендоринга без Packagist и декомпозиция `delivery` + `installer`**. Проверенные выводы `DR-21` (однофайловый загрузчик), `DR-22` (пределы защиты PHP) и `DR-24` (WAL/PITR) считаем базовыми ограничениями и **не повторяем** целиком.

## 2. Критически важное ограничение для поиска (НЕ искать наши проекты на GitHub)

> **СТОП — ПРОЧИТАЙ ВНИМАТЕЛЬНО.** Системы **Axioma Soft, CoreX, FlexCMS, FlexStore, FlexCRM, Packman, AzGuard, Vaulter, Chatom, Tenant, Commerz, Themeply** — это **закрытые, экспериментальные, внутренние разрабатываемые проекты**, которых **нет на публичном GitHub, Packagist или npm**.
>
> **Запрещено** искать их в интернете, на GitHub или додумывать их исходный код. Для фактов о нашей системе опирайся **строго** на описание в разделе 3 ниже. Веб-поиск используй **исключительно** для изучения публичных практик поставки, вендоринга, апдейтеров, миграторов и CLI мировых PHP/CMS-платформ.

## 3. Подробный контекст нашей системы

### 3.1. Новая стратегическая модель поставки (из требований владельца)

- **Никакого Packagist и `AxiomaStudio`.** Namespace строго `CoreX\...` и `FlexCMS\...`.
- **Двухуровневое физическое вендорирование (чтобы не связываться с CI-токенами для приватных репозиториев!):**
  - Мы независимо разрабатываем собственные пакеты (`packman`, `azguard`, `vaulter`, `chatom`, `tenant`, `commerz`, `themeply`), скоро у них появятся теги и версионность.
  - Внутри **`corex/extra/vendors/`** физически клонируются/копируются свежие версии 5 репозиториев (`packman` — 8 пакетов, `azguard` — 4, `chatom` — 7 полностью, `vaulter` — 2 базовая версия, `tenant` — 4). При обновлении разработчик запрашивает синхронизацию: код перезаписывается по тегу, при необходимости адаптируются классы ядра `CoreX`, фиксируется манифест (`manifest.json`).
  - Внутри **`flexcms/extra/`** физически вшит **`extra/corex/`** (сам `CoreX` со своими завендоренными `extra/vendors/`!) плюс **`extra/vendors/commerz/`** (11 пакетов) и **`extra/vendors/themeply/`** (`css`).
- **Доставка клиенту:** установщик скачивается с нашего сервера и разворачивает готовую самодостаточную поставку `FlexCMS` (или `FlexStore`).

### 3.2. Текущий хаос в `packages/delivery`, `installer/` и `profiles/`

1. **`packages/delivery` (`FlexCMS\Delivery\`, 128 файлов — 5 разных доменов в одном пакете!):**
   - `Trust/` (29 файлов: `ApplyReceipt`, `BlockDataVerifier`, `CanonicalJson`, `DeliveryVerifier`, `EnvelopeVerifier`, `LocalPolicy`, `ReceiptVerifier`, `ReleaseVerifier`, `RotateTrust`, `SequenceGuard`, `Data/*` — криптоподписи, лицензии, ротация ключей).
   - `Installation/` (19 файлов: `Fpm`, `Host`, `InstallCommand`, `PlanInstall`, `ProbeInstall`, `RunInstall`, `RunStep`, `ReleaseFiles`, `Step`, `InstallStepContributor`, `HomePublisher`).
   - `Schema/` (28 файлов: `ApplySchema`, `CompareSchema`, `CatalogDeltaValidator`, `CatalogSnapshotDiffer`, `DisposableDatabaseGuard`, `MigrationInspector`, `MigrationStaticAnalyzer`, `PgCatalogIntrospector`, `PlanSchema`, `SchemaGroupExecutor`, `SchemaLockGuard`, `SqlTokenLexer`, `VendorMigrationResolver` — тяжёлая PG-диагностика и планирование миграций).
   - `Recovery/` (25 файлов: `ApplyRestriction`, `RestrictionJournal`, `ReplayRestrictions`, `RotateRestoreEpoch`, `ReconcileRecovery`, `VerifyOutcomes`, `VerifyRestoredSet`, `Data/*`).
   - `Release/` (22 файла: `CheckCompatibility`, `CurrentPointer`, `DeploymentHealth`, `PlanFallback`, `ProbeRelease`, `ReconcileRelease`, `RefreshProcesses`, `WriteBarrier`, `WriteBarrierMiddleware`, `HealthProbeContributor`).
2. **`installer/` (отдельный composer-пакет, 19 файлов):**
   - `StageOne`, `Preflight`, `ActivationClient`, `ArtifactVerifier`, `CatalogClient`, `EmergencySwitch`, `HttpTransport`, `PrivateState`, `ReleaseLock`, `SecretScrubber`, `Setup`, `SetupActivationFlow`, `SetupStepRunner`, `SharedConfiguration`, `StagingTree`.
   - Заметное концептуальное пересечение с `delivery/Installation` и `delivery/Trust`.
3. **`profiles/`:** `cms/`, `store/`, `studio/` (по `composer.json` + `composer.lock`) и 10 json-файлов в корне (`boot.json`, `locks.json`, `origins.json`, `providers.json`, `repository.sha256`, `schema-map.json`, `theme.json`, `workspace.json`, `writers.json`).
4. **Плюс разбросанное в `FlexCMS`:** `tools/schema/` (`FlexCMS\SchemaTool\`), `scripts/`, `release/`, `build/`, `content/Migration/SiteBundle*`, `storefront/Installation/SeedDemo`.

## 4. Мировые системы и ориентиры для глубокого сравнения

1. **1С-Битрикс (`bitrixsetup.php` + `SiteUpdate`)** — эталон простоты коробочной установки и инкрементальных обновлений для клиента без DevOps-команды (и уроки безопасности/конфликтов с кастомом).
2. **Craft CMS (Console Upgrader + `craft update` + Project Config)** — чистый опыт обновления живого проекта, контроля лицензии и совместимости плагинов.
3. **Shopware 6 (`shopware-installer.phar.php` + Flex + Recovery + System Checks)** — как одна система обслуживает и установку на обычный VPS, и CI/Git-воркфлоу студий.
4. **WordPress Core Upgrader + WP-CLI** — эталон удобнейшего Developer CLI и предсказуемого опыта разработчика.
5. **Практики vendoring'а в зрелых монорепо** (Go `vendor/`, PHP `composer path`/`mozart`/`php-scoper`/git-subtree/tarball-sync с lock-манифестами и проверками целостности SHA-256).

## 5. Что конкретно спроектировать и приложить (4 обязательных артефакта)

### 5.1. Целевая декомпозиция `delivery` + `installer` + `profiles`
Разложи 128 файлов `delivery` + 19 файлов `installer` + `profiles/` + `tools/schema/` по понятным, утилитарным, самодокументируемым местам:
- Что превращается в чистые пакеты/модули (например, `platform`/`system`, `install`, `schema`/`migrations`, `licensing`/`trust`, `update`/`recovery` — предложи **оптимальное минимальное** число, без пере-дробления!).
- Какие функции из `delivery/Schema` на самом деле должны жить в **`packman/schema`** (чтобы не дублироваться в каждом продукте!).
- Куда уходят `profiles/` и 10 json-файлов в их корне, чтобы структура репозитория выглядела аккуратно и чисто.

### 5.2. Инженерный конвейер физического вендоринга (`vendor-sync` CLI)
Спроектируй надёжный, воспроизводимый, **без-CI-токенный** процесс синхронизации:
`Private Repos (git tags vX.Y.Z)` → `corex/extra/vendors/*` → `CoreX tests & adaptation` → `flexcms/extra/corex/ + flexcms/extra/vendors/{commerz,themeply}` → `Signed Release Archive`.
- Точная схема **`extra/manifest.json`** (репозиторий, тег, полный commit SHA, дерево/подмножество пакетов — например `vaulter` только `core`+`media`, `chatom` все 7!, дата, SHA-256, заметки совместимости).
- Как исключить вложенный `.git`, мусорные `tests/`/`docs/` в prod-сборке и конфликт двух копий одного пакета (например, чтобы `packman` и `vaulter` не продублировались в `vendor/` дважды!).
- Что делать, если локально пришлось временно пропатчить вендоренный файл, а потом пришёл новый `vendor-sync` (обнаружение дрейфа!).
- Защита от двойного вложения (`flexcms/extra/corex/extra/vendors/` → автозагрузка Composer и размер архива!).

### 5.3. Коммерческий жизненный цикл установки и обновления на сервере клиента
Спроектируй сквозной понятный флоу (Mermaid `flowchart LR` + таблица команд и постусловий):
`bootstrap (1 PHP-файл) → preflight → activate (ключ) → install → doctor → upgrade (N → N+1 с откатом!) → backup/restore`.
Особо разбери **главный сценарий клиента**: «Студия наделала кастомов в `app/` и своих модулях, через полгода выходит `FlexCMS 1.4` с обновлённым `CoreX` и `Commerz` — как обновиться за 5 минут и не потерять ни заказы, ни кастомизацию?».

### 5.4. Единый Developer & Ops CLI (`flex` / `php artisan flex:*`) и кит переноса сайтов
- Компактная, запоминающаяся таблица команд (уровня WP-CLI / Craft CLI / Laravel Sail):
  - Для разработки платформы (`vendor:sync`, `vendor:status`, `module:make`, `block:make`, `type:make`, `arch:check`)
  - Для эксплуатации сайта (`flex:install`, `flex:doctor`, `flex:update`, `flex:backup`, `flex:restore`, `flex:publish`, `flex:cache:warm`, `theme:audit`)
  - Для миграции реальных сайтов клиентов (`flex:import:wordpress`, `flex:import:bitrix`, `flex:bundle:export/import`, генератор 301-редиректов и отчёта потерь).

## 6. Граничные случаи и проверка целостности (6 сценариев)

1. **Конфликт версий в двух уровнях `extra/vendors/`:** `CoreX` притащил `packman 0.1.4`, а `Commerz` в `flexcms/extra/vendors/commerz` ожидает `packman 0.1.5` (или другую версию `brick/money` / `laravel/framework`).
2. **Случайная правка файла внутри `extra/vendors/`:** как `vendor:status` / CI мгновенно ловит несанкционированный дрейф от задекларированного тега в `manifest.json`?
3. **Обновление живого сайта упало на 7-й из 10 миграций БД** после того, как клиент уже получил 2 заказа во время окна подготовки (урок `expand/contract` + `write barrier` + безопасный откат кода).
4. **Недоступность сервера обновлений/лицензий** (оффлайн-интранет, корпоративный файрвол, временный сбой нашего сайта) — как установка продолжает работать и обновляться из локального подписанного архива?
5. **Чистая установка на обычный VPS без Docker и без Node.js:** какие именно расширения PHP, бинарники и шаги нужны для старта за 2 минуты?
6. **Миграция реального сайта с 1С-Битрикс или WordPress** (500 страниц, 3000 картинок, 1000 URL со старыми слагами, 200 товаров, 3 формы) — какие этапы автоматизированы CLI, а какие требуют ручного ревью студии?

## 7. Возражения, антипаттерны и требования к доказательствам

- **Проверь главную гипотезу:** физическое вендорирование (копирование репозиториев прямо в `extra/vendors/` и в `flexcms/extra/corex/`) резко упрощает CI и независимость от Packagist — **но какова скрытая цена** (размер git-истории, огромные diff в PR, риск расхождения копий в `corex` и `flexcms`, задержка исправления багов)? Предложи чёткие инженерные меры компенсации (например, выделенные коммиты `vendor(packman): sync v0.1.5`, `.gitattributes linguist-vendored`, исключение тестов/артефактов в release-архиве, один скрипт проверки SHA).
- Назови **1 соблазнительное усложнение**, от которого стоит отказаться (например, собственная распределённая система доставки дельта-патчей поверх PHP вместо цельных подписанных release-архивов `releases/vX.Y.Z` + symlink-переключение).
- Используй метки `[LOCAL]`, `[VERIFIED]`, `[PROPOSED]`, `[ASSUMPTION]`, ссылки на публичную документацию (Shopware, Craft, WordPress, Composer, Git) с версиями.

## 8. Формат итогового отчёта

Верни один автономный отчёт в GitHub-Flavored Markdown, пригодный для сохранения как `R12.md`. Заголовки второго уровня строго в этом порядке:

1. `## 1. Решения A12-1 и A12-2 (резюме)`
2. `## 2. Сравнение моделей поставки и вендоринга`
3. `## 3. Декомпозиция delivery/installer, vendor-sync, жизненный цикл и CLI (четыре артефакта)`
4. `## 4. Шесть граничных случаев`
5. `## 5. Цена физического вендоринга и меры компенсации`
6. `## 6. План перехода и связи с R01, R03, R06, R08`
7. `## 7. Возражения, антипаттерны и источники`

Таблицы, схемы `manifest.json`, короткие bash/CLI-примеры и текстовый Mermaid допустимы. Без HTML-виджетов, SVG и картинок. Не переписывай бриф.
