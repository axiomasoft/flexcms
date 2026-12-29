# Карта интеграции `CoreX` (COREX-INTEGRATION-MAP v2)

> Как все 17 web-agnostic пакетов `core/` работают вместе с 7 read-only вендорами и обслуживают `FlexCMS`, `FlexStore` и `FlexChat` без дублирований ([ADR-001](adr/ADR-001-monorepo-topology-and-corex-boundary.md), [ADR-004](adr/ADR-004-corex-operations-unified-api-and-mcp-security.md), [ADR-008](adr/ADR-008-unified-identity-access-azguard-and-tenancy.md)).

## 1. Устранение 9 системных дублей

| # | Дубль в текущем коде | Канонический владелец v2 | Что ликвидируется |
|---|---|---|---|
| 1 | Двойной вендоринг `flexcms/extra/corex/extra/vendors/` | Плоский `extra/vendors/` (7 read-only) | Вложенный `extra/corex/` |
| 2 | `corex/access` (`MatrixPanel`, `aut_*`) vs `AzGuard` | `AzGuard` + `AzGuard\Scopes` + сжатый `core/access` (~18 ф.) | 36 файлов в `core/access`, 4 таблицы `aut_*` |
| 3 | `Sites\Auth\SiteUser` / `Authorize` vs `AzGuardPlugin` | Eloquent `StaffUser` (`AzGuardSubject`) + `Site` (`ModelAssignmentScopeDefinition`) | 14 IAM-файлов в `packages/sites`, `CmsFilamentSurfaceGate`, `EditorsPage` |
| 4 | `BoxedTenantContext` / `SiteExecution` vs `Tenant\Tenant` | `CoreX\Context\ExecutionContext` над `Tenant\Tenant::run()` | 5 контекстных классов и 3 queue-класса `sit_work` в `packages/sites` |
| 5 | `SiteSettingsRepository` (`sit_site_settings`) vs `CoreX\Settings` | `core/core` (`sys_settings`, каскад `global → tenant → site`, autoload ≤ 64 КБ) | `sit_site_settings` и `SiteSettingsRepository` |
| 6 | Разрозненные контроллеры/API vs `corex/operations` | `core/operations` (205 ф., `OperationContext`, `sys_api_idempotency`) | Ручные REST-обработчики и самодельные коды ошибок |
| 7 | `packages/delivery/src/Schema/` vs `tools/schema/` | `core/schema` (PG-ядро) + `packages/content/src/Blueprints/` (AST) | `tools/schema/`, 26 файлов из `delivery/Schema/` |
| 8 | `packages/media-publication` (`GrantRef`) vs `core/media` + `Vaulter` | `Vaulter` → `core/media` (`med_tombstones`) → `packages/media` | 33 файла `media-publication` и 3 адаптера в `app/Publication/` |
| 9 | `AdminPanelPluginRegistry` + `app/Bridge/` vs `core/panels` | `core/panels` (`WithPanels` → `PanelContribution`) + `AzGuardPlugin` | `app/Bridge/` (14 ф.), `PublicationPanel` (+ 2 Blade), 7 legacy `*FilamentPlugin` |

## 2. Матрица пакетов `core/` и профилей поставок

| Пакет `core/` | `editions/cms` (min) | `editions/store` | `editions/store-enterprise` | SaaS (`tenant/postgres`) | Ключевое изменение v2 |
|---|:---:|:---:|:---:|:---:|---|
| `core/core` | Да | Да | Да | Да | `ScopeDimension`, `sys_settings` каскад, `sys_lifecycle_locks`, `CoreX\Modules\*`, `Null*`-контракты |
| `core/schema` | Да | Да | Да | Да | Выделен из `delivery/Schema/`; `SchemaGroupExecutor` |
| `core/access` | Да | Да | Да | Да | Сжат 56 → ~18 ф. (только мост к `AzGuard`, 6 `PrincipalKind`, `FieldAccessProjector`) |
| `core/operations` | Да | Да | Да | Да | Перенесён из upstream (205 ф.); `OperationContext`, `LocalFastRead`, IETF draft-09, OpenAPI `public`/`admin` |
| `core/media` | Да | Да | Да | Да | Расширен до DAM-ядра (`med_folders`, `med_tags`, `med_tombstones`, 3 видимости, SVG, `Vips`/`Gd`/`Imgproxy`) |
| `core/panels` | Да | Да | Да | Да | `PanelContribution`, `SettingsCluster`, `DeveloperCluster`, `SafeWidgetBoundary`, `Cmd+K` |
| `core/custom-fields` | Опц. | Да | Да | Да | `scope_id`, `FieldVisibility`, `GIN (jsonb_path_ops)`, JSON Schema |
| `core/intl` | Опц. | Да | Да | Да | Eager `LocaleContext` + deferred (`DeferrableProvider`) `brick/money`/валюты/территории |
| `core/search` | Опц. | Да | Да | Да | Поглотил `search-custom-fields` + `search-intl`; `scope_id`, `locale`, `visibility` |
| `core/search-meilisearch` | Опц. | Опц. | Да | Опц. | Подписанные Tenant Tokens |
| `core/notifications` | Опц. | Да | Да | Да | `scope_id` во всех таблицах `ntf_*` |
| `core/webhooks` | Опц. | Да | Да | Да | Standard Webhooks HMAC-SHA256, circuit breaker, replay |
| `core/import-export` | Опц. | Да | Да | Да | Плоский CSV/XLSX с field-visibility фильтром (не для `SiteBundle`!) |
| `core/scheduler` | Опц. | Да | Да | Да | Перенесён из upstream (15 ф., `sys_wakeup_requests`) |
| `core/workflow` | Опц. | Опц. | Да | Опц. | Перенесён из upstream (30 ф.) + `sys_workflow_approvals` (`ApprovalBatch`) |
| `core/tenancy` | Нет | Нет | Нет | **Да** | Поверх реального `tenant/postgres` (`SchemaSearchPath`, `PostgresLifecycle`) |
| `core/tools` | Опц. | Опц. | Опц. | Опц. | Перенесён из upstream (29 ф., `McpToolEndpoint` `2025-11-25`) + opt-in `#[McpExposure]` + бан `AiAgent` |

## 3. Профиль изоляции `config/corex-context.php`

- `single_site` / `multi_site`: `Tenant\Enums\IsolationMode::Single` (0 SQL overhead, `core/tenancy` не грузится).
- `saas`: `Tenant\Enums\IsolationMode::Tenant` поверх реального `tenant/postgres` (выделенная схема/БД на тенанта, `SchemaSearchPath` с `pg_temp` в конце, `RuntimePostgresBindingVerifier` с Ed25519 маршрутом).
- Управляющий контур: `Tenant\Enums\IsolationMode::Central` + независимый кластер `control` (`corex_scope_routes`, `corex_scope_tickets`, `corex_provider_observations`).

Подробные таблицы классов и сжатия `core/access`: [02-core-context-access-ops-tools.md](specs/classes/02-core-context-access-ops-tools.md).
