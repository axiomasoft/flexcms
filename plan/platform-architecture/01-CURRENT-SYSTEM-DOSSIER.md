# 01. Фактическое досье текущей системы (срез кода)

Этот документ фиксирует **реальную** структуру репозиториев `corex` и `flexcms` (число файлов, namespace, зависимости, файлы и диагностированные проблемы) как единый источник правды для проектирования vNext.

- **Стек:** PHP `>=8.5 <8.7`, Laravel `^13.0`, Filament `^5.0`, Livewire `^4.0`, PostgreSQL 17, Blade, Tailwind / `@themeply/css`.
- **Модель поставки:** без публичного Packagist и без `AxiomaStudio` в названиях/namespace. Приватные библиотеки клонируются физически в `corex/extra/vendors/`. Сам `corex` физически вшивается в `flexcms/extra/corex/`, а в `flexcms/extra/vendors/` лежат `commerz` и `themeply`.

---

## 1. Уровень 1 — CoreX (`corex/monorepo`, 23 пакета)

Расположение: `/home/vostrikov/projects/packages/corex/packages/`. Типы пакетов по `extra.packman.package-type`: **1 foundation** + **15 capabilities** + **7 integrations** = **23 пакета**.

| Пакет | Тип | Namespace | Файлов | Ответственность | Используется во FlexCMS? |
|---|---|---|---:|---|---|
| `corex/core` | foundation / kernel | `CoreX\` | 311 | `Audit`, `Config`, `Context`, `Data`, `Database`, `Departments`, `Errors`, `Features`, `Foundation`, `Invocation`, `Messaging`, `Observability`, `Scheduling`, `Settings`, `Storage`, `Time`, фасад `CoreX` | **Да** |
| `corex/access` | capability | `CoreX\Access\` | 56 | RBAC/ACL, видимость записей, матрицы ролей, прямые гранты поверх `azguard/core` | **Да** |
| `corex/media` | capability | `CoreX\Media\` | 49 | Приватный жизненный цикл медиа, конверсии, вложения поверх `vaulter/core` + `vaulter/media` | **Да** |
| `corex/panels` | integration | `CoreX\Panels\` | 5 | Мост доверенного контекста CoreX для `packman/panels` и saved views | **Да** |
| `corex/chat` | integration | `CoreX\Chat\` | 7 | Tenant-safe интеграция с полной линейкой `chatom/*` | **Да** (только `flexcms/chat`) |
| `corex/tenancy` | capability | `CoreX\Tenancy\` | 212 | Account/workspace lifecycle, domain trust, provisioning, impersonation поверх `tenant/core` | Нет |
| `corex/operations` | capability | `CoreX\Operations\` | 205 | Диспетчер операций, валидация, идемпотентность, bulk, cost, OpenAPI, версионирование | Нет |
| `corex/custom-fields` | capability | `CoreX\CustomFields\` | 95 | Версионируемые схемы пользовательских полей и JSONB-значения в PostgreSQL | Нет |
| `corex/intl` | capability | `CoreX\Intl\` | 82 | Локали, деньги (`brick/money`), курсы валют, территории, переводы | Нет |
| `corex/search` | capability | `CoreX\Search\` | 103 | Авторизованный поиск, проекции, поколения индексов в PostgreSQL | Нет |
| `corex/import-export` | capability | `CoreX\ImportExport\` | 55 | Потоковый CSV/NDJSON импорт/экспорт записей с квитанциями | Нет |
| `corex/notifications` | capability | `CoreX\Notifications\` | 65 | Устойчивые уведомления, inbox, дайджесты, предпочтения | Нет |
| `corex/webhooks` | capability | `CoreX\Webhooks\` | 50 | Подписки, подписи, доставка, ретраи, реплей вебхуков | Нет |
| `corex/scheduler` | capability | `CoreX\Scheduler\` | 15 | Одноразовое отложенное планирование задач | Нет |
| `corex/recurrence` | capability | `CoreX\Recurrence\` | 20 | Разворачивание повторений по RFC 5545 | Нет |
| `corex/tasks` | capability | `CoreX\Tasks\` | 95 | Проекты, этапы, спринты, задачи, учёт времени | Нет |
| `corex/workflow` | capability | `CoreX\Workflow\` | 30 | Движок бизнес-процессов | Нет |
| `corex/tools` | capability | `CoreX\Tools\` | 29 | Runtime инструментов для AI/MCP поверх `corex/operations` | Нет |
| `corex/recurring-tasks` | integration | `CoreX\RecurringTasks\` | 21 | Материализация повторяющихся задач | Нет |
| `corex/tasks-workflow` | integration | `CoreX\TasksWorkflow\` | 9 | Захват Workflow при завершении задачи | Нет |
| `corex/search-custom-fields` | integration | `CoreX\SearchCustomFields\` | 6 | Проекция custom fields в поиск | Нет |
| `corex/search-intl` | integration | `CoreX\SearchIntl\` | 9 | Локализованная проекция для поиска | Нет |
| `corex/search-meilisearch` | integration | `CoreX\SearchMeilisearch\` | 12 | Адаптер Meilisearch для `corex/search` | Нет |

> **Наблюдение:** FlexCMS сейчас напрямую использует только **5 из 23** пакетов CoreX. При этом в CoreX лежат явно доменные/прикладные куски (`Departments` внутри `corex/core`, `tasks`, `recurring-tasks`, `tasks-workflow`), чьё присутствие рядом с ядром требует переосмысления.

---

## 2. Завендоренная экосистема (`extra/vendors/`)

### Внутри `corex/extra/vendors/` (5 репозиториев, 25 подпакетов)

| Репозиторий | Подпакеты | Ключевые примитивы и сильные идиомы |
|---|---|---|
| `packman` (8) | `core`, `modules`, `plugins`, `schema`, `panels`, `filament`, `devtools`, `testkit` | Атрибуты `#[Api]`, `#[Spi]`, `#[Internal]`; фасеты `Packman\Extensions\Contracts` (`WithCapabilities`, `WithPanels`, `WithSlots`, `WithConfiguration`, `WithDatabaseSettings`, `WithSchema`, `WithDatabaseRegistration`, `WithDiagnostics`, `WithFeatureFlags`, `WithLifecycleHooks`, `WithUpgradeHook`); `ModuleDefinition`/`ModuleManifest`/`ModuleLifecycle`/`ModuleActivationGate`; `ExtensionPlugin`/`DeclaredContributions`; `SchemaSet`/`SchemaMigrator`/`SchemaPlanner`; `PanelBuilder`/`SavedViews`; `PackmanFilamentPlugin` |
| `azguard` (4) | `core`, `filament`, `scopes`, `audit` | Чистый типизированный фасад `AzGuard`, `PanelRegistry`, `PanelBuilder`, `PanelProvider`, `Permissions`, `Roles`, `Policies`, `Storage`, `Sources`, `Tenancy`, `AzGuardPlugin` (UI ролей/прав), `AssignmentScope`, аудит |
| `vaulter` (2 — базовая версия) | `core`, `media` | `Kernel`, `Custody`, `Idempotency`, `Operations`, `Security`, `Doctor`, `Cas`, `BlobPins`, `Content`, `Encryption` |
| `chatom` (7 — полная линейка) | `core`, `attachments`, `forum`, `poll`, `voice-message`, `webhooks`, `testkit` | 40+ доменов в `core` (`Spaces`, `Channels`, `Messages`, `Members`, `Realtime`, `Outbox`, `Plugins`, `Panels`, `Presence`, `Search`, `Agents`) |
| `tenant` (4) | `core`, `laravel`, `panels`, `postgres` | `DataScope`, `TenantRuntime`, интеграции с Laravel, Filament-панелями и PostgreSQL RLS |

### Внутри `flexcms/extra/`

- `extra/corex/` — вшитый снимок CoreX (`LICENSE`, `extra/`, `packages/`).
- `extra/vendors/commerz/` — 11 подпакетов (`core`, `catalog`, `pricing`, `inventory`, `shipping`, `sales` — 6 подключены; `b2b`, `full`, `promotions`, `stored-value`, `subscriptions` — в наличии, не подключены).
- `extra/vendors/themeply/` — 1 подпакет (`css`: дизайн-токены и слои CSS).

---

## 3. Уровень 2 — FlexCMS (`flexcms/monorepo`, 11 пакетов + хост-слой)

Расположение: `/home/vostrikov/projects/flexcms/packages/`.

| Пакет | Composer-имя | Namespace | Файлов | Что внутри | Главная боль |
|---|---|---|---:|---|---|
| `sites` | `flexcms/sites` | `FlexCMS\Sites\` | 61 | `SiteScope`, `SiteUser`, `EditorialAccess`, `SiteSettingsRepository`, `AdminPanelPluginRegistry`, `CmsFilamentSurfaceGate`, `ModulePermissionContributor`, `Queue/*`, `Installation/*` | Пересекается с `azguard`, `tenant`, `corex/access`, `corex/core` Settings и `delivery/Installation` |
| `content` | `flexcms/content` | `FlexCMS\Content\` | 81 | Страницы, меню, общие секции, черновики/ревизии, 16 блоков (`Breadcrumbs`, `CtaBanner`, `Divider`, `FaqAccordion`, `FeatureGrid`, `Gallery`, `Group`, `Heading`, `Hero`, `Image`, `Link`, `RichText`, `Stats`, `Testimonial`, `Text`, `TextMedia`), `Editing/*`, `Preview/*`, `Migration/SiteBundle*` | Смешивает авторство документов, инспектор превью и экспорт/импорт сайта (`SiteBundleExporter`) вместо `corex/import-export` |
| `publication` | `flexcms/publication` | `FlexCMS\Publication\` | 76 | Поколения публикаций, маршруты, редиректы, SEO (`SitemapGenerator`, `RobotsGenerator`), `Http/V1/PageMapper`, `Cache/*`, 6 реестров блоков/маршрутов | Разделён с `content` и `render` неестественным швом; свой `Http/V1` мимо `corex/operations` |
| `render` | `flexcms/render` | `FlexCMS\Render\` | 36 | Компиляция блоков (`Compiler/*`), темы и переопределения (`Themes/*`, `ResolveVariant`), сборка ассетов, `SafeRichTextRenderer`, `BlockDataSourceRegistry` | Отдельный реестр `BlockDataSourceRegistry`, разрыв с `content` и `themes/` |
| `media-publication` | `flexcms/media-publication` | `FlexCMS\MediaPublication\` | 33 | Публикация производных изображений, `AllowPublication`, `RevokeGrant`, `MediaRoutes`, `MediaLibraryPage` | **Нелепое имя пакета**; выглядит как заплатка над `corex/media` вместо единой Media/DAM-подсистемы |
| `forms` | `flexcms/forms` | `FlexCMS\Forms\` | 13 | Формы, приём заявок, `InboxPage`, блок `Contact` | Минималистичен; нет унифицированной интеграции с уведомлениями, вебхуками и CRM |
| `extensions` | `flexcms/extensions` | `FlexCMS\Extensions\` | 23 | Декларативные расширения, `DeclarativeBlockModule`, `CompositeModuleDiscovery`, блок `Notice`, `ExtensionsPage` | Не встроен в единый Module SDK поверх `packman/modules` + `packman/plugins` |
| `delivery` | `flexcms/delivery` | `FlexCMS\Delivery\` | 128 | **5 разных доменов в одном пакете:** `Trust/` (подписи), `Installation/` (шаги установки), `Schema/` (PG-интроспекция/дифф/миграции), `Recovery/` (WAL/журнал запретов), `Release/` (переключение/write barrier/health) | **Монолитный «мешок»**, невозможно понять назначение по имени |
| `storefront` | `flexstore/storefront` | `FlexStore\Storefront\` | 52 | Витрина поверх 6 пакетов Commerz, корзина/чекаут/заказы, блок `OfferGrid`, свой `Events/OutboxDispatcher` + `CurlExchangeTransport`, Filament-страницы | Дублирует страницы в Filament (`CatalogPage` + `StoreCatalogPage`, `StoreOrdersPage` + `OrderListPage`); собственный `CurlExchangeTransport` мимо `corex/webhooks` |
| `chat` | `flexcms/chat` | `FlexCMS\Chat\` | 10 | Сайт-чат поверх `corex/chat` и `chatom/*`, блок `ChatWidget`, `ChatSpacesPage` | Простой адаптер, пример как можно тонко связывать с CoreX |
| `studio-pickup` | `studio/pickup` | `Studio\Pickup\` | 48 | Демо-пункты самовывоза + блок `PickupPoints` + **спрятанный внутри движок code-first типов** (`Types/*`, `Schema/CompilePickupType`, `FormProposal`, `ProposalDiffBuilder`, `ProposalPhpAstVerifier`, `Generated/*`) | **Демо-пакет протекает прямо в `packages/`!** А ценный движок типов контента заперт внутри него |

### Хост-слой и окружение FlexCMS

- **`app/Bridge/Boot/`** (6 файлов) — загрузка профилей, адаптеры рантайма.
- **`app/Bridge/Admin/`** (8 файлов) — `AdminPanel`, `SitePanel`, `EditNode`, `RequireSite`, Blade-шаблоны.
- **`app/Providers/PublicationBindings.php`** (164 строки) — ручной композиционный клей между `Publication`, `MediaPublication`, `Extensions`, `Delivery` и `StudioPickup`.
- **`app/Publication/`** (14 файлов) — ручные адаптеры (`ActiveImageUses`, `DisableExtensionCoordinator`, `ExtensionGateAdapter`, `ExtensionPublicationGuard`, `HideExtension`, `PanelChanges`, `PreparePageImages`, `PublicationPanel`, `PublishHome`, `StudioPoints`, `media-restrictions.php`).
- **`app/Filament/`** (3 файла) — `Dashboard`, `SiteOverviewWidget`.
- **`installer/`** (19 файлов) — автономный загрузчик (`StageOne`, `Preflight`, `ActivationClient`, `ArtifactVerifier`, `Setup`, `EmergencySwitch`), концептуально пересекается с `delivery/Installation` и `delivery/Trust`.
- **`profiles/`** — `cms/`, `store/`, `studio/` + 10 служебных json-манифестов.
- **`themes/`** — `agency/`, `showcase/`.

---

## 4. Сильные инженерные идиомы (эталон для тиражирования)

Из `AzGuard`, `Packman`, `Vaulter`, `Chatom` и `CoreX` стоит взять как единый стандарт платформы:

- Строгая дисциплина видимости API: PHP-атрибуты `#[Api]`, `#[Spi]`, `#[Internal]`.
- Единые метаданные пакета `extra.packman.{schema-version, package-type, stability, profile, error-prefix, owns}`.
- Машиночитаемые ошибки по RFC 9457 (`ProblemDefinition`) вместо разрозненных `Denied` с произвольными строками.
- Типизированный компактный фасад как точка входа (образец — `AzGuard.php`, `CoreX.php`).
- Вертикально упорядоченные директории внутри пакетов (`Contracts`, `Data`, `Enums`, `Errors`, `Exceptions`, `Internal`, `Laravel`).
- Строгие инструменты качества: Pint, PHPStan (с extension rules), Rector, `composer-dependency-analyser`, архитектурные тесты.

---

## 5. Матрица дублирований и фрагментации

### Дублирования «Уже есть в CoreX / Vendors ↔ Переизобретено во FlexCMS»

| Потребность | Уже есть в CoreX / Vendors | Что сейчас во FlexCMS |
|---|---|---|
| Настройки сайта / системы | `CoreX\Settings` + `Packman\Extensions\WithDatabaseSettings` | `FlexCMS\Sites\SiteSettingsRepository` |
| Экспорт / импорт данных | `corex/import-export` | `FlexCMS\Content\Migration\SiteBundleExporter` / `Importer` |
| Единые операции + REST/OpenAPI | `corex/operations` | `FlexCMS\Publication\Http\V1\PageMapper` + ad-hoc контроллеры |
| Надёжная доставка событий / вебхуков | `CoreX\Messaging\Outbox` + `corex/webhooks` | `FlexStore\Storefront\Events\OutboxDispatcher` + `CurlExchangeTransport` |
| Пользовательские типы / поля | `corex/custom-fields` (JSONB) | `Studio\Pickup\Types\*` + `Schema\*` (code-first таблицы) — не интегрировано в платформу |
| Права, роли, скоуп, мультитенантность | `azguard/*` + `tenant/*` + `corex/access` + `corex/tenancy` | 5-й слой в `FlexCMS\Sites` (`SiteScope`, `SiteUser`, `EditorialAccess`, `SiteAccessGuard`, `BoxedTenantContext`) |
| Управление медиа | `vaulter/media` + `corex/media` | Отдельный пакет `flexcms/media-publication` + клей в `app/Publication/` |
| Админ-панели и представления | `packman/panels` + `packman/filament` + `azguard/filament` | `AdminPanelPluginRegistry` + `CmsFilamentSurfaceGate` + `app/Bridge/Admin/` |

### Разрозненные реестры и точки расширения (12+ механизмов вместо одного SDK)

- В `Packman`: `packman/modules` (`ModuleDefinition`, `ModuleManifest`, `Extender`) **И** `packman/plugins` (`ExtensionPlugin`, `DeclaredContributions`) **И** фасеты `packman/core/src/Extensions`.
- В `FlexCMS\Sites`: `AdminPanelPluginRegistry`, `ModulePermissionContributor`.
- В `FlexCMS\Render`: `BlockDataSourceRegistry`.
- В `FlexCMS\Content`: `BlockPreviewRegistry`.
- В `FlexCMS\Publication`: `BlockApiProjectorRegistry`, `BlockSnapshotRegistry`, `PublicBlockPresenterRegistry`, `ReservedSubtreeRegistry`, `PublicationGuard`, `SnapshotVerifier`, `CatalogRouteAdapter`, `ExtensionGate`.
- В `FlexCMS\Delivery`: `InstallStepContributor`, `HealthProbeContributor`, `VendorMigrationResolver`.
- В `FlexCMS\Extensions`: `DeclarativeBlockModule`, `CompositeModuleDiscovery`.
- В `app/`: 164 строки ручной склейки в `app/Providers/PublicationBindings.php`.
