# Таксономия сущностей и 3 топологии развёртывания

Этот документ формализует ментальную модель экосистемы **FlexCMS + FlexCRM**: 5 сущностей (`App`, `Site`, `Module`, `Component`, `Package`), реальная связь `App → 1..N Sites` в коде и 3 режима развёртывания с единым `OperationBus`.

## 1. Иерархия 5 сущностей

```mermaid
flowchart TD
  Package["Package (Composer: core/*, vendor/*, сторонняя)"] --> Module["Module (ModuleDefinition + ModuleContract)"]
  Module --> SsrBlock["Component: SsrBlock (0 JS по умолч.)"]
  Module --> AdminWidget["Component: AdminWidget (AdminKit)"]
  Module --> SpaPlacement["Component: SpaPlacement (Nuxt / iframe)"]
  App["App (rt_apps + AppDescriptor + AppSettingsDto)"] -->|"подключает"| Module
  App -->|"в CMS обслуживает 1..N (site_sites.app_id)"| Site["Site (Host -> App -> Site -> 421)"]
  Site -->|"отрисовывает"| SsrBlock
  App -->|"публикует"| AdminWidget
  App -->|"публикует"| SpaPlacement
```

### 1.1 `App` vs `Site` — реальная связь в коде и БД

| Критерий | `App` (`core/runtime`, `rt_apps`) | `Site` (`packages/site`, `site_*`) |
|---|---|---|
| Что это | Единица композиции, деплоя и изоляции модулей (`cms`, `crm`, `files`, `messenger`, `feed`, `ai`) | Публичный веб-канал доставки контента (домен, `path_prefix`, локали, тема, релизный указатель, SEO) |
| Кто владеет | `core/runtime` (слой `platform`, нужен **всем** продуктам) | `packages/site` (слой `cms`, нужен **только** веб-витринам) |
| Связь в данных | `rt_apps (installation_id, app_id PK, slug, ...)` | **`site_sites.app_id uuid NOT NULL`** (без межмодульного FK) |
| Контекст исполнения | **`ExecutionContext::$appId`** (обязательное поле во всех проекциях) | `ScopeDimension($tenantId, 'site', $siteId)` |
| Порядок маршрутизации `Host` | **Шаг 1:** `Host` → `App` (единый роутер на инсталляцию) | **Шаг 2:** внутри `App` → `site_bindings` (longest-specific-match → `421 Misdirected Request`) |
| Настройки (DTO) | `AppSettingsDto` (уровень `app` в каскаде) | `SiteSettingsDto` (уровень `site` в каскаде) |
| SQL-оверхед в не-CMS клетках | 1 закэшированная запись в `rt_apps` | **0 таблиц, 0 запросов, 0 байт памяти** |

### 1.2 `Module` (как интернет-магазин `FlexStore`, `packages/seo`, `packages/chat`)
- Реализует `Packman\Modules\Contracts\Definition\ModuleDefinition` + `FlexCMS\Sdk\ModuleContract` (`homeApp()`, `serviceProviderClass()`).
- Придерживается правила **один владелец на каждую таблицу** (проверяется `TableOwnershipArchTest`; модуль может иметь несколько префиксов, если это явно зафиксировано в `ownership.md`, например `core/tenancy`).
- Встроенные изолированные модули `flexcms`: `site`, `render`, `blocks`, `content`, `publication`, `media`, `seo`, `chat` (на `chatom` — комментарии/чат/будущий форум), `forms`, `bundle`.
- Выносимые по требованию репозитории: `flexstore` (платный), `flexcms-bitrix-migrate` (бесплатный), `flexcms-search-meilisearch` (бесплатный).

### 1.3 `Component` — 3 формальных подтипа (0 таблиц, 0 прямых мутаций SQL)
1. **`SsrBlock`:** серверные Blade-блоки (`packages/blocks`, `OfferGrid`, `ChatWidget`). В `RenderMode::Public` — **0 байт** editor-маркеров и **0** вызовов `OperationBus` (данные приходят предвыбранным снапшотом из `publication`).
2. **`AdminWidget`:** поля/слайд-оверы/виджеты Filament 5 + Livewire 4 (`MediaPickerField`, `JsonSchemaSettingsForm`, `EntitySelectorField`, `FlexSlideOver`).
3. **`SpaPlacement`:** декларативный `AppPlacementDescriptor` (`native_vue`, `sandboxed_iframe`, `server_action_modal`, `federated_sibling_shell`) для Nuxt 4 SPA.

### 1.4 `Package` (полная свобода Composer)
- Любой PHP-пакет в `core/*`, `packages/*`, `extra/vendors/*` или из Packagist (`vendor/*`).
- Каждый `composer.json` внутри монорепо декларирует **`"extra": {"flexcms": {"layer": "foundation|platform|cms"}}`** — AST-тест выводит разрешённые зависимости динамически из PSR-4 autoload (и проверяет уникальность PSR-4 префиксов!).

## 2. Три глобальных профиля развёртывания (`RuntimeTopology`)

> **Важно:** `topology` задаётся **один раз на всю инсталляцию** в `bootstrap/cache/flex-topology.php` (единый источник правды; в `rt_apps` не дублируется!).

| Характеристика | `classic` (Shared Hosting) | `modular-box` (Коробка 1 БД) | `distributed` (Zero-Trust Cloud) |
|---|---|---|---|
| Контейнеры | 0 (обычный хостинг) или 1 | 1 app + worker (+ realtime/scheduler для CRM) | 12 PHP + 9 infra/sidecars (21 конт.) |
| Изоляция БД | `IsolationMode::Single` (0 SQL RLS) | **Полный `ENABLE + FORCE` InitPlan RLS** (та же схема `acc_<hex>`, без `tenant-postgres` и `CREATEDB`, самоподписанный `tenant_binding`) | `IsolationMode::Tenant` (`tenant/postgres`, DB-per-account + Ed25519 `tenant_binding`) |
| `OperationBus` вызов модуля | `local` (`OperationPipeline`) + `BusInTransactionGuard` | `local` с `SET LOCAL ROLE <prefix>_runtime` и свежими GUC на каждом хопе | `wire:<appSlug>` (HMAC-SHA256 + RFC 8785 JCS + `<app>_wire_commands`) |
| `core/outbox` драйвер | `ClassicOutboxDriver` (`sys_outbox_events` с lease, ordering, `sys_outbox_receipts`) | `ClassicOutboxDriver` или `PartitionedPgOutboxDriver` | `PartitionedPgOutboxDriver` (дневные партиции + DirtySet + `FencedConsumer` + `IntentWorker`) |
| HTTP-рантайм | PHP-FPM (`pm.max_requests = 500`), `strictBackendAffinity = false` (дружелюбен к PgBouncer) | **Строгий `pm.max_requests = 1` по умолчанию** (`Octane` запрещён; `N>1` только после `RequestStateLeakTest`) | Строгий `pm.max_requests = 1`, `octane_forbidden = true`, `strictBackendAffinity = true` |
| Блокировка scheduler | `database` (Redis не обязателен) | `database` или `redis` | `redis` (`alwaysOnOneServer`) |
| Ассеты админки | Предсобранные в `public/vendor/flex-admin/` (**0 Node.js в проде**) | Предсобранные | Статическая SPA / предсобранные |

## 3. Честная прозрачность `OperationBus`

```php
$result = $operationBus->dispatch(
    operationId: 'crm.leads.create',
    input: new CreateLeadInput(name: $data->name, email: $data->email), // строго JsonSchemaValueObject
    context: $ctx, // единый CoreX/FlexCMS\Sdk\Operations\OperationContext (с deadline!)
    idempotencyKey: $key,
);
```

- **`BusInTransactionGuard`** отклоняет вызов `OperationBus::dispatch()` при `transactionLevel() > 0` **во всех топологиях** (единая ошибка `bus_in_transaction`). Если операция гарантированно локальна во всех профилях, разрешён явный `#[AllowInTransaction]` (проверяется `TopologyCompiler`).
- Единый **`OperationPipeline`** обслуживает и `local`, и `wire:<appSlug>` — одинаковая проверка прав, одинаковая идемпотентность и одинаковый `422 missing_idempotency_key`.
- Перенос `FlexStore` из `app/` в отдельный `apps/store/` не меняет ни одной строки вызывающего модуля.
