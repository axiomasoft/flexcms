# Целевая карта пакетов и репозиториев экосистемы (v3)

## 1. Базовый репозиторий `flexcms` (после `P09`)

### 1.1 `extra/vendors/` — 6 базовых read-only MIT-вендоров
| Вендор | Тип | Пакеты | Целевой общий SHA |
|---|---|---|---|
| `packman` | Composer | `core`, `schema`, `modules`, `panels`, `plugins`, `filament`, `devtools`, `testkit` (8) | `22c62dbb` (после `UR-01`) |
| `azguard` | Composer | `core`, `scopes`, `filament`, `audit` (4) | `f8357d26` (`UR-03`) |
| `tenant` | Composer | `core`, `laravel`, `postgres`, `panels` (4) | `6f29e3f6` (`UR-02`) |
| `vaulter` | Composer | `core`, `media` (2) | `5fac0d63` |
| `chatom` | Composer | `core`, `attachments`, `forum`, `poll`, `voice-message`, `webhooks`, `testkit` (7) | `1c2b8683` |
| `themeply` | npm | `@themeply/css` (в `flexcms`), 6 пакетов (в `flexcrm`) | `dbb1817` (`UR-04`) |

*(Уходит только `commerz` → `flexstore`. Имена всех Composer-вендоров едины в обеих системах без `rewrite.packages` — см. `M01`.)*

### 1.2 `core/*` — платформенные слои `foundation` и `platform` (0 импортов из `cms`, `FlexStore\*`, `FlexCrm\*`, `App\*`)

| # | Каталог | Composer | Namespace | Слой | Статус / роль |
|---:|---|---|---|---|---|
| 1 | `core/sdk` | `flexcms/sdk` | `FlexCMS\Sdk\` | `foundation` | **Новый (`P02`)**: Ring-1 `ModuleContract`, атрибуты `#[Operation]`, `OperationContext`, `SettingsScopeHierarchy`, `AppPlacementDescriptor` |
| 2 | `core/kernel` | `flexcms/kernel` | `FlexCMS\Kernel\` | `foundation` | **Из `flexcrm` (`P02`)**: `TenantSqlTransaction` (`strictBackendAffinity`), `RlsPolicyBuilder`, JCS, `MoneyAmount`, `SqlLexer`, `StateMachine` |
| 3 | `core/foundation` | `flexcms/foundation` | `FlexCMS\Foundation\` | `foundation` | Переименован из `core/core` (`P01`): `ExecutionContext` (+ `$appId`), `ScopeDimension`, `ModuleCompiler`, `CascadeSettingsStore` (`global`, XChaCha20) |
| 4 | `core/schema` | `flexcms/schema` | `FlexCMS\Schema\` | `foundation` | `SchemaGroupExecutor`, PG 17/19 интроспекция и блокировки |
| 5 | `core/identity` | `flexcms/identity` | `FlexCMS\Identity\` | `platform` | **Из `site` (`P03`)**: `users`, `customers` (`scope_type`+`scope_id`), `sessions` |
| 6 | `core/access` | `flexcms/access` | `FlexCMS\Access\` | `platform` | Тонкая обёртка (`<= 22` файлов) над `azguard` |
| 7 | `core/wire` | `flexcms/wire` | `FlexCMS\Wire\` | `platform` | **Из `flexcrm` (`P04`)**: подписанный RPC, единый PG 17+ `WireCommandStore` (`<app>_wire_commands`) |
| 8 | `core/outbox` | `flexcms/outbox` | `FlexCMS\Outbox\` | `platform` | **Из `flexcrm` (`P04`)**: `ClassicOutboxDriver` (lease, ordering, `sys_outbox_receipts`) + `PartitionedPgOutboxDriver` + `IntentWorker` (`lease_epoch`) |
| 9 | `core/runtime` | `flexcms/runtime` | `FlexCMS\Runtime\` | `platform` | **Из `flexcrm` (`P05`)**: `AppBootstrap`, `AppDescriptor` (`rt_apps`), `TopologyCompiler`, `ConnectionHygiene`, `OperationPipeline` |
| 10 | `core/operations` | `flexcms/operations` | `FlexCMS\Operations\` | `platform` | `OperationBus` + `BusInTransactionGuard` + `SqlIdempotencyStore` + OpenAPI + budgets |
| 11 | `core/panels` | `flexcms/panels` | `FlexCMS\Panels\` | `platform` | Обобщён (`P06`): surface-agnostic `NavigationRegistry`, `SlotRegistry` (`FormSlotHandler`), `SettingsSchemaRegistry`, `SearchProviderRegistry`, `AppPlacementRegistry` |
| 12 | `core/admin-kit` | `flexcms/admin-kit` | `FlexCMS\AdminKit\` | `platform` | **Новый (`P07`)**: Filament 5 / Livewire 4, `FlexResource`/`FlexPage`/`FlexSlideOver`, `MediaPickerField`, `JsonSchemaSettingsForm`, `renderHook(HEAD_END)` ассеты |
| 13 | `core/dam` | `flexcms/dam` | `FlexCMS\Dam\` | `platform` | Переименован из `core/media` (`P01`): `med_*`, `SvgSanitizer`, URL `/media/p/` |
| 14 | `core/trust` | `flexcms/trust` | `FlexCMS\Trust\` | `platform` | Повышен (`P03`): Ed25519 `Verify/*` (0 Laravel), `trust/keys.json` |
| 15 | `core/setup` | `flexcms/setup` | `FlexCMS\Setup\` | `platform` | Повышен (`P03`): Stage-2 оркестратор (`stp_steps`), `SetupSchemaCommand` очищен в `P03` |
| 16 | `core/system` | `flexcms/system` | `FlexCMS\System\` | `platform` | Повышен (`P03`): `CurrentPointer`, `WriteBarrier`, PITR `Recovery/*`, `RestrictionJournal` |
| 17 | `core/extensions` | `flexcms/extensions` | `FlexCMS\Extensions\` | `platform` | Повышен (`P03`): `ext_scope_grants` |
| 18 | `core/tools` | `flexcms/tools` | `FlexCMS\Tools\` | `platform` | MCP `2025-11-25`, `#[McpExposure]`, `AiAgentPolicyGuard` |
| 19 | `core/workflow` | `flexcms/workflow` | `FlexCMS\Workflow\` | `platform` | `WorkflowIntentStore`, `ApprovalBatch` |
| 20 | `core/notifications` | `flexcms/notifications` | `FlexCMS\Notifications\` | `platform` | `ntf_*` |
| 21 | `core/webhooks` | `flexcms/webhooks` | `FlexCMS\Webhooks\` | `platform` | Standard Webhooks HMAC-SHA256 |
| 22 | `core/scheduler` | `flexcms/scheduler` | `FlexCMS\Scheduler\` | `platform` | `sys_wakeup_requests` |
| 23 | `core/search` | `flexcms/search` | `FlexCMS\Search\` | `platform` | PG FTS (`srch_*`); Meilisearch выносится в `P09` |
| 24 | `core/custom-fields` | `flexcms/custom-fields` | `FlexCMS\CustomFields\` | `platform` | JSONB + GIN `jsonb_path_ops` |
| 25 | `core/import-export` | `flexcms/import-export` | `FlexCMS\ImportExport\` | `platform` | CSV/XLSX (`xfer_*`) |
| 26 | `core/intl` | `flexcms/intl` | `FlexCMS\Intl\` | `platform` | Опциональный (`intl_*`) |
| 27 | `core/tenancy` | `flexcms/tenancy` | `FlexCMS\Tenancy\` | `platform` | Опциональный SaaS (`root_*`, `wsp_*`, `tnt_user_profiles`, без дубля `users` и без `sessions`) |
| 28 | `core/testing` | `flexcms/testing` | `FlexCMS\Testing\` | `foundation` | **Из `flexcrm` (`P02`, dev)**: PG-провизионер, `LaravelDestructiveGuard`, PHPUnit `^11.5 \|\| ^12 \|\| ^13` |

### 1.3 `packages/*` — 10 встроенных изолированных пакетов (`layer: "cms"`)
`site` (`site_sites.app_id`), `render`, `blocks`, `content`, `publication`, `media`, **`seo`** (новый встроенный в `P07`, привязан к ревизиям), **`chat`** (перенесён из `products/chat` в `P09`, без жёсткого `flexcms/site`), `forms`, `bundle` (чистый `SiteBundle` v2, без Bitrix/WP/1C).

### 1.4 Прочие каталоги `flexcms`
- `bootstrapper/` — Stage-1 установщик (0 Laravel/vendor).
- `editions/` — `platform-core`, `cms`, `agency`.
- `trust/keys.json` — публичный keyring подписи `platform-dist`.
- `docs/extraction-receipts/` — квитанции выноса `flexstore`, `flexcms-bitrix-migrate`, `flexcms-search-meilisearch`.

## 2. Вынесенные репозитории (ровно 3)
1. **`flexstore`** (платный): `store-core`, `cms-bridge`, `b2b`, `promotions`, `stored-value`, `subscriptions`, `1c-exchange`, вендор `commerz` из upstream.
2. **`flexcms-bitrix-migrate`** (бесплатный): `BitrixImporter` + CLI/AdminKit UI.
3. **`flexcms-search-meilisearch`** (бесплатный): драйвер Meilisearch.

## 3. Репозиторий `flexcrm` (после `P13`)
- `apps/{central,crm,files,messenger,feed,ai}` — 6 клеток `distributed`.
- `apps/box` — профиль `modular-box` (через `architecture/manifests/profiles.json` + `gate --profile=box`, с `BoxControlPlane` и опц. `bridge-sites-flexcms`).
- `modules/crm/Sdk` (`flexcrm/crm-sdk`) — единственный CRM-SDK (`packages/` очищен от дублей!).
- `frontend/` — Nuxt `4.7.1` + Vue `3.6` + Naive UI `2.45.3` + `@themeply/*` (`dbb1817`).
- `.private-platform/flexcms/dist/` — проверенный подписанный `type: "artifact"` `platform-dist`.
