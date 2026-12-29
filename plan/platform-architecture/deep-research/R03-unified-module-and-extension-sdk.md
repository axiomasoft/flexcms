# R03. Единый Module & Extension SDK поверх Packman

## 1. Роль, цель и ключевые вопросы

Выполни самостоятельное глубокое исследование на русском языке с позиции архитектора расширяемых PHP-платформ (создателя SDK для модулей, плагинов и маркетплейсов). Результат нужен для полной унификации системы регистрации и жизненного цикла модулей в двухуровневой платформе `CoreX → FlexCMS` поверх уже существующего фундамента `Packman`. Реализацию не начинай.

- **A03-1.** Как объединить два параллельных механизма `Packman` (`packman/modules` и `packman/plugins` + фасеты `Packman\Extensions`) и **12+ разрозненных реестров `FlexCMS`** в **ОДИН** канонический, декларативный Module & Extension SDK, полностью ликвидировав ручную склейку в `app/Providers/PublicationBindings.php`?
- **A03-2.** Как в рамках этой единой модели чисто развести 4 вида расширений: (1) встроенные модули платформы, (2) опциональные официальные пакеты (`FlexStore`, `Chat`, `Forms`), (3) студийный PHP-код конкретного сайта и (4) устанавливаемые расширения из маркетплейса?

**Границы со смежными исследованиями.** `R01` определяет список пакетов; `R02` — единые термины и структуру папок; `R04` — слой операций/API; `R11` — декларативный вклад модулей в меню/экраны Filament 5; `R12` — физическую доставку, подпись и обновление архивов. В отличие от старых `DR-05` (стиль кода) и `DR-23` (бизнес-модель маркетплейса), здесь проектируется **сам единый программный контракт и жизненный цикл Module SDK**.

## 2. Критически важное ограничение для поиска (НЕ искать наши проекты на GitHub)

> **СТОП — ПРОЧИТАЙ ВНИМАТЕЛЬНО.** Системы **Axioma Soft, CoreX, FlexCMS, FlexStore, FlexCRM, Packman, AzGuard, Vaulter, Chatom, Tenant, Commerz, Themeply** — это **закрытые, экспериментальные, внутренние разрабатываемые проекты**, которых **нет на публичном GitHub, Packagist или npm**.
>
> **Запрещено** искать их в интернете, на GitHub или додумывать их исходный код по случайным одноимённым репозиториям. Для фактов о нашей системе опирайся **строго** на описание в разделе 3 ниже. Веб-поиск используй **исключительно** для изучения публичных мировых CMS, фреймворков и систем плагинов.

## 3. Подробный контекст нашей системы

### 3.1. Общая картина двухуровневой системы `CoreX → FlexCMS`

- **Стек:** PHP `>=8.5 <8.7`, Laravel `^13.0`, Filament `^5.0`, Livewire `^4.0`, PostgreSQL 17.
- **Поставка:** чистые namespace `CoreX\...` и `FlexCMS\...` (без `AxiomaStudio` и без Packagist). `packman`, `azguard`, `vaulter`, `chatom`, `tenant` физически вендорены в `corex/extra/vendors/`; сам `CoreX` вшит в `flexcms/extra/corex/`; `commerz` и `themeply` — в `flexcms/extra/vendors/`.
- **Принцип:** неприкосновенного кода нет — мы можем доработать `Packman` и полностью перепроектировать слой регистрации в `CoreX` и `FlexCMS`, чтобы подключение любого модуля выглядело как магия чистоты и предсказуемости.

### 3.2. Что уже есть в `Packman` и какая фрагментация возникла во `FlexCMS`

**Сильный фундамент в `extra/vendors/packman` (8 пакетов: `core`, `modules`, `plugins`, `schema`, `panels`, `filament`, `devtools`, `testkit`):**
- В `packman/core/src/Extensions/`: богатый набор фасетных контрактов и трейтов:
  - `Composition`: `WithCapabilities`, `WithPanels`, `WithSlots` (`ProvidesCapabilities`, `ProvidesPanels`, `ContributesToSlots`).
  - `Configuration`: `WithConfiguration`, `WithDatabaseSettings` (`Configurable`, `InteractsWithDatabaseSettings`).
  - `Persistence`: `WithSchema`, `WithDatabaseRegistration` (`OwnsSchema`, `RegistersInDatabase`).
  - `Runtime`: `WithDiagnostics`, `WithFeatureFlags`, `WithLifecycleHooks`, `WithUpgradeHook` (`ProvidesDiagnostics`, `DeclaresFeatureFlags`, `HasLifecycleHooks`).
  - Плюс `ExtensionInspector`, `ExtensionFacetProfile`, `ExtensionFacetRegistrar`.
- В `packman/modules`: `ModuleDefinition`, `ModuleManifest`, `ModuleDiscovery`, `ModuleRegistrar`, `ModuleCompilation`, `CompiledRegistryStore`, `ModuleRegistry`, `EditionAwareModuleRegistry`, `ModuleStateReader`, `EntityRegistry`, `Extender`, `ManifestSectionCompiler`, `ModuleLifecycle` (`enable`, `disable`, `uninstall`, `upgrade`, `repair`), `EnableHook`, `DisableHook`, `UpgradeHook`, `PurgeHook`, `ModuleActivationGate`, `LifecycleLockStrategy`.
- В `packman/plugins`: `ExtensionPlugin`, `PluginActivationGate`, `PluginInspector`, `Capabilities`, `Contributions`, `DeclaredContributions`, `Extensions`.
- В `packman/schema`: `SchemaSet`, `SchemaSetProvider`, `SchemaMigrator`, `SchemaPlanner`, `SchemaMigrationGuard`, `SpaceSchema`.
- В `packman/panels` + `packman/filament`: `PanelBuilder`, `SavedViews`, `PackmanFilamentPlugin`.
- В `AzGuard`, `Chatom`, `Vaulter` уже используется схожая идея: например, `ForumPlugin`, `PollPlugin`, `AttachmentsPlugin`, `WebhooksPlugin`, `VoiceMessagePlugin` в `Chatom`; `AuditPlugin`, `ScopesPlugin`, `AzGuardPlugin` в `AzGuard`; `CoreModule`, `MediaModule` в `Vaulter`.

**Проблема во `FlexCMS` — вместо одного SDK выросли 12+ разрозненных реестров и ручной клей:**
- Пример текущего модуля `packages/sites/src/SitesModule.php`: наследует `ModuleDefinition`, реализует `SchemaSetProvider` и `WithSchema`, внутри `rights()` вручную делает `app()->tagged(ModulePermissionContributor::class)` с `try/catch (\Throwable)`.
- Реестры и contributor-интерфейсы, разбросанные по 6 разным пакетам:
  - `FlexCMS\Sites`: `AdminPanelPluginRegistry`, `ModulePermissionContributor`, `SiteChannelValidator`, `PublicFormSubmissionGate`, `ProfileRuntimeContext`.
  - `FlexCMS\Render`: `BlockDataSourceRegistry`.
  - `FlexCMS\Content`: `BlockPreviewRegistry`.
  - `FlexCMS\Publication`: `BlockApiProjectorRegistry`, `BlockSnapshotRegistry`, `PublicBlockPresenterRegistry`, `ReservedSubtreeRegistry`, `PublicationGuard`, `SnapshotVerifier`, `CatalogRouteAdapter`, `ExtensionGate`.
  - `FlexCMS\Delivery`: `InstallStepContributor`, `HealthProbeContributor`, `VendorMigrationResolver`.
  - `FlexCMS\Extensions`: `DeclarativeBlockModule`, `CompositeModuleDiscovery`.
- В результате в `app/Providers/PublicationBindings.php` (164 строки!) живёт **ручная композиция всего со всем**: `if (class_exists(ReadGrant::class))`, `if (class_exists(PreparePointSnapshot::class))`, `$this->app->extend(ExtensionGate::class, ...)`, `$this->app->tag(ExtensionPublicationGuard::class, PublicationGuard::class)` и т. д.
- Плюс в `packages/storefront` (в отличие от других модулей `FlexCMS`, которые используют `*Module extends ModuleDefinition`) внезапно используется `Plugins/StorefrontPlugin.php`! А в `packages/extensions` — вообще отдельный `Packman/DeclarativeBlockModule.php`.
- **Итог:** чтобы добавить один новый модуль с блоком, таблицей, правами, маршрутом, настройками, страницей в админке и проверкой здоровья, разработчик вынужден знать **десяток разных механизмов** в 6 разных пакетах.

## 4. Мировые системы и ориентиры для глубокого сравнения

Разбери реальные механизмы регистрации, компиляции и жизненного цикла модулей:
1. **1С-Битрикс D7 Modules** — простота `install/index.php`, `DoInstall()`, регистрация событий, прав, агентов, меню, опций, компонентов и зависимость модулей (и его главные минусы).
2. **Shopware 6 (Bundles vs Apps)** — как чётко разделены доверенные PHP-бандлы (Symfony) и безопасные декларативные/webhook-приложения (Apps с `manifest.xml`).
3. **October CMS / Winter CMS (`Plugin.php`)** — легендарная лаконичность единого класса плагина (`pluginDetails`, `registerComponents`, `registerNavigation`, `registerPermissions`, `registerSettings`, `registerFormWidgets`, `boot`).
4. **Craft CMS (Plugins vs Modules)** — как в одном интерфейсе сосуществуют устанавливаемые плагины и локальные проектные модули студии.
5. **Magento 2 (Modules + DI + `module.xml` + Plugins/Interceptors)** — сила декларативного обнаружения и `setup:upgrade`, **плюс** где наступает переусложнение.
6. **Drupal 10/11 (Plugins / Attributes / Services / `.info.yml`)** — типизированная расширяемость на PHP-атрибутах.
7. **WordPress (Hooks: actions/filters)** — почему неструктурированные глобальные хуки превращаются в хаос и как сделать безопасную замену (`WithSlots` + типизированные события + явный приоритет/арбитраж).
8. **Symfony Bundles (`Extension` / CompilerPass)** — компиляция реестра во время сборки без runtime-рефлексии и `class_exists()`.

## 5. Что конкретно спроектировать и приложить (4 обязательных артефакта)

### 5.1. Целевая архитектура единого `Module` / `Extension` SDK поверх `Packman`
Спроектируй **одну** непротиворечивую модель (объединив `packman/modules`, `packman/plugins` и фасеты `Packman\Extensions`):
- Точно реши: **что такое `Module`, что такое `Plugin`, что такое `Extension`, что такое `Facet`**, нужно ли слить `packman/modules` и `packman/plugins` или провести между ними железную границу.
- Приведи **полный читаемый PHP 8.5 эскиз** одного эталонного модуля (например, `FormsModule` или `BlogModule`), объявляющего сразу: метаданные, зависимости, схему БД, права, настройки, блоки, маршруты, операции API, вклад в админку, события/вебхуки, проверки здоровья и хуки жизненного цикла.
- Покажи, как **компилируется** единый манифест (zero runtime `class_exists()`, zero `try/catch` в `rights()`).

### 5.2. Матрица ликвидации всех 12+ старых реестров и `PublicationBindings.php`
Составь точную таблицу: **Каждый старый реестр / contributor из раздела 3.2 → Чем заменяется в едином Module SDK → Кто владелец → Как регистрируется при компиляции**. Отдельно покажи, как `app/Providers/PublicationBindings.php` сокращается с 164 строк до ~0–15 строк (чистого выбора профиля/конфига хоста).

### 5.3. Полный жизненный цикл модуля и защита от частичных сбоев
Опиши конечный автомат (state machine + Mermaid `stateDiagram-v2`):
`discovered → compiled → installed → enabled → configured → upgraded → disabled → uninstalled → purged`
Отдельно покажи на каждом переходе:
- Что происходит со схемой БД (`SchemaMigrator`), правами (`AzGuard`), настройками (`CoreX\Settings`), кэшем/компилированным реестром и опубликованными страницами (если на странице использовался блок этого модуля!).
- Где проверяется лицензия/допуск редакции (`ModuleActivationGate`) отдельно от пользовательских прав (`AzGuard`).
- Как работает установка/отключение для конкретного сайта (в мультисайте) vs глобально для установки.

### 5.4. Сравнение 4 уровней расширений на одном бизнес-сценарии
На одном и том же примере (скажем, виджет/блок «Опрос» или «Пункты выдачи» с таблицей, правом доступа и страницей в админке) покажи разницу в разработке, безопасности, правах и обновлении между:
1. Встроенным модулем ядра `FlexCMS`.
2. Опциональным официальным пакетом (`FlexStore` / `Chat`).
3. Проектным модулем студии (локальный PHP в репозитории клиента).
4. Устанавливаемым расширением из маркетплейса (декларативный пакет без произвольного PHP vs доверенный подписанный пакет).

## 6. Граничные случаи и проверка целостности (6 сценариев)

1. **Блок модуля уже опубликован на 40 страницах**, и администратор нажимает «Отключить модуль» — что видят посетители и редактор, теряются ли данные?
2. **Конфликт двух модулей:** оба пытаются зарегистрировать один префикс URL (`/catalog`), один код блока (`hero`), один префикс таблиц или один слот админки.
3. **Зависимость модулей:** `FlexStore` зависит от `Catalog` и `Media`, а студийный модуль зависит от `FlexStore` — что происходит при попытке отключить `Media` или обновить `FlexStore` с несовместимой мажорной версией?
4. **Отказ одного фасета во время компиляции / запуска** (например, битая миграция или недоступный health-probe) — как не уронить всю админку и дать диагностируемый отказ `doctor`?
5. **Оффлайн-сборка и кэширование конфигурации Laravel:** как работает `ModuleRegistry` в режиме `config:cache`, `route:cache` и под Laravel Octane / Swoole (без утечек состояния между запросами)?
6. **Консолидация `Packman` с `AzGuard` / `Chatom` / `Vaulter`:** как плагины `Chatom` (`ForumPlugin`, `PollPlugin`) и `AzGuard` (`AuditPlugin`, `ScopesPlugin`) должны соотноситься с новым единым SDK, чтобы экосистема оставалась цельной?

## 7. Возражения, антипаттерны и требования к доказательствам

- **Проверь главную гипотезу:** не превратится ли один огромный `Plugin.php` в стиле October CMS в god-class на 800 строк для крупных модулей (`FlexStore`, `Content`)? Покажи, как фасеты + автообнаружение/декларация сохраняют лаконичность и для 5-файлового, и для 80-файлового модуля!
- Назови **1 соблазнительное усложнение**, от которого стоит отказаться (например, самописная OSGi/динамическая перезагрузка классов в PHP-процессе или глобальные нетипизированные хуки WordPress).
- Используй метки `[LOCAL]`, `[VERIFIED]`, `[PROPOSED]`, `[ASSUMPTION]`, ссылки на официальную документацию мировых систем с версиями. Не выдумывай несуществующие классы нашей системы.

## 8. Формат итогового отчёта

Верни один автономный отчёт в GitHub-Flavored Markdown, пригодный для сохранения как `R03.md`. Заголовки второго уровня строго в этом порядке:

1. `## 1. Решения A03-1 и A03-2 (резюме)`
2. `## 2. Сравнение систем модульности и плагинов`
3. `## 3. Единый Module & Extension SDK (четыре артефакта)`
4. `## 4. Шесть граничных случаев`
5. `## 5. Баланс «компактный модуль vs крупный модуль» и производительность`
6. `## 6. План миграции Packman + FlexCMS и связи с R01, R02, R11, R12`
7. `## 7. Возражения, антипаттерны и источники`

Таблицы, короткие PHP-эскизы и текстовый Mermaid допустимы. Без HTML-виджетов, SVG и картинок. Не переписывай бриф.
