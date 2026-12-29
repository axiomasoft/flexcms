# Целевая карта пакетов платформы (TARGET-PACKAGE-MAP v2)

> Точная топология единого монорепозитория ([ADR-001](adr/ADR-001-monorepo-topology-and-corex-boundary.md)). Каждому каталогу соответствует ровно один namespace, один `ModuleDefinition` (где применимо) и одна граница в `tests/Arch/PackageDependencyArchTest.php`.

## 1. Архитектурная диаграмма слоёв

```mermaid
flowchart TD
  Editions["editions/{cms,store,store-enterprise,agency}"] --> Products["products/store/* · products/chat"]
  Editions --> Packages["packages/* (12 FlexCMS)"]
  Products --> Bridge["products/store/cms-bridge"]
  Bridge --> Packages
  Products --> StoreCore["products/store/core (0 FlexCMS)"]
  StoreCore --> Core["core/* (17 CoreX)"]
  Packages --> Core
  Core --> Vendors["extra/vendors/* (7 read-only)"]
  Studio["studio/ (shared/studio/)"] --> Packages
  Studio --> Products
  Boot["bootstrapper/ (0 Laravel/vendor)"] -. "inline Verify/*" .-> TrustVerify["packages/trust/src/Verify/"]
```

## 2. Read-Only вендоры (`extra/vendors/`, 7 экосистем)

Управляются исключительно через `extra/manifest.json` + `scripts/sync-vendors.php` (`composer vendor:verify`). Любые изменения оформляются через [specs/upstream-requests/](specs/upstream-requests/README.md).

| Вендор | Пин | Подпакеты | Роль в платформе |
|---|---|---|---|
| `packman` | `0.1.4` | `core`, `modules`, `plugins`, `panels`, `schema`, `filament`, `devtools`, `testkit` | Модульный SDK, 11 фасетов `With*`, жизненный цикл `mod_*`, `SchemaMigrator`, `PackmanFilamentPlugin`, `packman/plugins` (обязателен для 4 вендоров) |
| `azguard` | `2.0.0` | `core`, `scopes`, `audit`, `filament` | Единый RBAC/grants/scopes/audit движок (`azg_*`), `AzGuardPlugin`, `Authorizes*` трейты |
| `vaulter` | `1.0.0` | `core`, `media` | CAS-хранилище байтов, `BlobPins`, 2-фазный GC, `ClamAvContentScanner`, `v_blobs`, `v_outbox*` |
| `tenant` | `1.0.0` | `core`, `laravel`, `postgres`, `panels` | `IsolationMode::Single\|Tenant\|Central`, `Tenant::run`, `SchemaSearchPath`, `PostgresLifecycle`, `PgDumpArchiveStore`, `RecoveryOperator` |
| `commerz` | `dea33caa` | `core`, `catalog`, `pricing`, `inventory`, `shipping`, `sales`, `promotions`, `b2b`, `subscriptions`, `stored-value`, `testkit` | Ядро торговли, `ConfirmedCheckout`, `cmz_checkout_offers`, `SaleTermsGuard` |
| `chatom` | `1.0.0` | `core`, `attachments`, `forum`, `poll`, `voice-message`, `webhooks`, `testkit` | Движок пространств, каналов, сообщений, форума, опросов, вебхуков |
| `themeon` (каталог `extra/vendors/themeply`) | `cd643b99` | `@themeply/css` | Дизайн-токены Tailwind v4 OKLCH |

## 3. Tier 1: `core/` (17 web-agnostic пакетов `CoreX\*`)

> **Инвариант:** 0 импортов `FlexCMS\*`, `FlexStore\*`, `FlexChat\*`, `App\*`. Загружаются выборочно по `editions/*` (минимальный `editions/cms` стартует с 6 обязательных пакетов: `core`, `schema`, `access`, `operations`, `media`, `panels`).

| # | Путь | Composer | Namespace | Источник | Статус |
|---|---|---|---|---|---|
| 1 | `core/core` | `corex/core` | `CoreX\Core\` | `extra/corex/packages/core` (311 ф.) | Обязательный |
| 2 | `core/schema` | `corex/schema` | `CoreX\Schema\` | Из `packages/delivery/src/Schema/` (~26 ф.) | Обязательный |
| 3 | `core/access` | `corex/access` | `CoreX\Access\` | `extra/corex/packages/access` (56 → ~18 ф.) | Обязательный |
| 4 | `core/operations` | `corex/operations` | `CoreX\Operations\` | Upstream `corex/packages/operations` (205 ф.) | Обязательный |
| 5 | `core/media` | `corex/media` | `CoreX\Media\` | `extra/corex/packages/media` (49 ф. → DAM) | Обязательный |
| 6 | `core/panels` | `corex/panels` | `CoreX\Panels\` | `extra/corex/packages/panels` (5 ф. → UI) | Обязательный |
| 7 | `core/custom-fields` | `corex/custom-fields` | `CoreX\CustomFields\` | `extra/corex/packages/custom-fields` (95 ф.) | Опциональный |
| 8 | `core/intl` | `corex/intl` | `CoreX\Intl\` | `extra/corex/packages/intl` (82 ф.) | Опциональный |
| 9 | `core/search` | `corex/search` | `CoreX\Search\` | Upstream `search` (103) + `search-custom-fields` (6) + `search-intl` (9) | Опциональный |
| 10 | `core/search-meilisearch` | `corex/search-meilisearch` | `CoreX\SearchMeilisearch\` | Upstream `corex/packages/search-meilisearch` (12 ф.) | Опциональный |
| 11 | `core/notifications` | `corex/notifications` | `CoreX\Notifications\` | `extra/corex/packages/notifications` (65 ф.) | Опциональный |
| 12 | `core/webhooks` | `corex/webhooks` | `CoreX\Webhooks\` | `extra/corex/packages/webhooks` (50 ф.) | Опциональный |
| 13 | `core/import-export` | `corex/import-export` | `CoreX\ImportExport\` | `extra/corex/packages/import-export` (55 ф.) | Опциональный |
| 14 | `core/scheduler` | `corex/scheduler` | `CoreX\Scheduler\` | Upstream `corex/packages/scheduler` (15 ф.) | Опциональный |
| 15 | `core/workflow` | `corex/workflow` | `CoreX\Workflow\` | Upstream `corex/packages/workflow` (30 ф.) | Опциональный |
| 16 | `core/tenancy` | `corex/tenancy` | `CoreX\Tenancy\` | `extra/corex/packages/tenancy` (212 ф.) | Только SaaS |
| 17 | `core/tools` | `corex/tools` | `CoreX\Tools\` | Upstream `corex/packages/tools` (29 ф., MCP `2025-11-25`) | Опциональный (AI/MCP) |

**Исключены из монорепо (CRM-only, остаются в архиве upstream `corex` / FlexCRM):** `tasks`, `tasks-workflow`, `recurrence`, `recurring-tasks` (4 пакета). `corex/chat` (7 ф.) переносится в `products/chat/`.

## 4. Автономный Stage-1 и Tier 2: `packages/` (12 пакетов `FlexCMS\*`)

| # | Путь | Composer | Namespace | Заменил / источник |
|---|---|---|---|---|
| 0 | `bootstrapper/` | `flexcms/bootstrapper` | `FlexCMS\Bootstrapper\` | Stage-1 из `installer/src/` (0 Laravel/`CoreX`/`vendor/`) |
| 1 | `packages/site` | `flexcms/site` | `FlexCMS\Site\` | Очищенный `packages/sites` (61 → ~26 ф.), `StaffUser`, `Customer`, `site_bindings` |
| 2 | `packages/trust` | `flexcms/trust` | `FlexCMS\Trust\` | `delivery/Trust/*` + 4 клиента из `installer/`; `src/Verify/` — zero-dep |
| 3 | `packages/setup` | `flexcms/setup` | `FlexCMS\Setup\` | `delivery/Installation/*` + 4 Stage-2 файла из `installer/` |
| 4 | `packages/system` | `flexcms/system` | `FlexCMS\System\` | `delivery/Release/*` + `delivery/Recovery/*` + `flex:doctor` |
| 5 | `packages/media` | `flexcms/media` | `FlexCMS\Media\` | Новый веб-слой над `core/media`; ликвидирует `packages/media-publication` |
| 6 | `packages/content` | `flexcms/content` | `FlexCMS\Content\` | Документы + `Blueprints` из `studio-pickup` + AST-компилятор из `tools/schema` |
| 7 | `packages/publication` | `flexcms/publication` | `FlexCMS\Publication\` | `Draft → Revision → Release`, `pub_routes`, SEO, 301/410 |
| 8 | `packages/render` | `flexcms/render` | `FlexCMS\Render\` | Stateless компилятор, 4-слойный каскад тем/вариантов, Blade |
| 9 | `packages/blocks` | `flexcms/blocks` | `FlexCMS\Blocks\` | 16 базовых блоков, вынесенных из `packages/content/blocks/` |
| 10 | `packages/forms` | `flexcms/forms` | `FlexCMS\Forms\` | Компакт-модуль форм поверх `core/{operations,notifications,webhooks}` |
| 11 | `packages/extensions` | `flexcms/extensions` | `FlexCMS\Extensions\` | Marketplace/подписанные пакеты данных, lease CAS |
| 12 | `packages/migrate` | `flexcms/migrate` | `FlexCMS\Migrate\` | Графовый `SiteBundle` v2 + WordPress WXR / Bitrix / 1C CommerceML |

## 5. Tier 3: Продукты, редакции, студия и примеры

| Путь | Namespace | Зависимости и правила |
|---|---|---|
| `products/store/core` | `FlexStore\Core\` | `commerz/{core,catalog,pricing,inventory,shipping,sales}` + `core/*`. **0 зависимостей от `FlexCMS\*`** |
| `products/store/cms-bridge` | `FlexStore\CmsBridge\` | `products/store/core` + `packages/{site,content,publication,render,blocks}` |
| `products/store/promotions` | `FlexStore\Promotions\` | Опционально (`commerz/promotions`, только `store-enterprise`) |
| `products/store/b2b` | `FlexStore\B2B\` | Опционально (`commerz/b2b`, только `store-enterprise`) |
| `products/store/subscriptions` | `FlexStore\Subscriptions\` | Опционально (`commerz/subscriptions`, только `store-enterprise`) |
| `products/store/stored-value` | `FlexStore\StoredValue\` | Опционально (`commerz/stored-value`, только `store-enterprise`) |
| `products/chat` | `FlexChat\` | Объединяет `packages/chat` + `corex/chat` (7 ф.) поверх `chatom/*` |
| `editions/{cms,store,store-enterprise,agency}` | — | Декларативный состав провайдеров, `SchemaSet`, `composer.lock`, ассеты (заменяет `profiles/`) |
| `config/platform/` | — | Платформенные политики, `trustedproxy.php`, `corex-context.php`, `writers.json` |
| `studio/` (`shared/studio/` на VPS) | `Studio\*` | Кастомизация конкретного проекта, переопределения блоков (`override.json`), темы |
| `examples/studio-pickup-demo` | `Examples\PickupDemo\` | Dev-only пример `Blueprint` и `studio/` (исключён из prod) |
| `examples/store-demo` | `Examples\StoreDemo\` | Dev-only демо-наполнение магазина (исключён из prod) |

## 6. Ликвидируемые legacy-каталоги

| Старый каталог | Куда переходит | Фаза удаления |
|---|---|---|
| `extra/corex/` | `core/*` (17 пакетов) + временный `core/chat` (до `P10`) + плоский `extra/vendors/` | [P01](phases/P01.md) / [P10](phases/P10.md) |
| `tools/schema/` | `packages/content/src/Blueprints/Compiler/` + `core/schema` | [P02](phases/P02.md) / [P06](phases/P06.md) |
| `installer/`, `profiles/`, `packages/delivery/` | `bootstrapper/`, `editions/`, `config/platform/`, `packages/{trust,setup,system}` | [P04](phases/P04.md) |
| `packages/media-publication/` | `core/media` + `packages/media` | [P05](phases/P05.md) |
| `packages/sites/` | `packages/site` (совместимые алиасы сняты в `P09`) | [P04](phases/P04.md) / [P09](phases/P09.md) |
| `packages/studio-pickup/` | `Blueprints` → `packages/content`; домен → `examples/studio-pickup-demo` | [P06](phases/P06.md) |
| `app/Bridge/`, `app/Publication/` | `core/panels`, `packages/{site,publication,media,extensions}` | [P09](phases/P09.md) |
| `packages/storefront/`, `packages/chat/` | `products/store/*`, `products/chat` | [P10](phases/P10.md) |
