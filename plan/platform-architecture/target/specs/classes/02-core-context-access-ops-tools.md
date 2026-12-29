# Классы 02: `ExecutionContext`, сжатие `core/access`, `core/operations`, `core/tools`

> Связанные спецификации: [COREX-INTEGRATION-MAP.md](../../COREX-INTEGRATION-MAP.md), [K03](../contracts/K03-execution-context-tenancy-and-octane.md), [K05](../contracts/K05-operations-idempotency-and-mcp.md). Фаза: [P03](../../phases/P03.md).

## 1. `ExecutionContext` поверх реального `extra/vendors/tenant` (`core/core`)

| Класс (`CoreX\Context\`) | Сигнатуры | Замечания |
|---|---|---|
| `ExecutionContext` (`final readonly`) | `installationId`, `tenantId`, `isolationMode` (`Tenant\Enums\IsolationMode`), `scope` (`ScopeDimension`), `locale`, `channel`, `restoreEpoch` | Никаких `site`/`Page` внутри `core/*` |
| `ScopeDimension` (`final readonly`) | `__construct(string $tenantId, string $scopeType, string $scopeId)` | Универсальное измерение (`site`, `store`, `workspace`) |
| `ExecutionContextRunner` | `run(ExecutionContext $ctx, Purpose $purpose, Closure $fn): mixed` | Оборачивает `Tenant\Tenant::run(Selection, Purpose, Closure)` с `try/finally` и `DB::forgetRecordModificationState()` |
| `ContextCacheKey` | `for(ExecutionContext $ctx, string $suffix): string` | Всегда формат `t:{tenant}:s:{scope}:l:{locale}:c:{channel}:{suffix}` |
| `TenantDatabaseProfile` | Реализация поверх `tenant/postgres`: `SchemaSearchPath`, `RuntimePostgresBindingVerifier`, `PgDumpArchiveStore` | Подключается только в профиле `saas` |

## 2. Точная таблица сжатия `core/access` (56 → ~18 файлов)

> **Корневая причина:** реальный `AzGuard` (`azg_*` + `azguard/scopes`) полностью заменяет параллельный матричный движок `aut_*`.

### УДАЛЯЮТСЯ (36 файлов дубля):
- **Фиктивный мост `MatrixPanel` (5):** `Access/Internal/{MatrixPanel,MatrixPolicy,MatrixPermission,MatrixCell,MatrixSubject}.php`.
- **Параллельный RBAC/SQL-движок (5):** `Access/Internal/{MatrixPermissions,DirectGrantLookup,ScopePredicate,ScopeAvailability,PermissionSurface}.php`.
- **Матричный компилятор (9):** `Contracts/RoleMatrixCompiler.php`, `Matrix/Contracts/{EntityActivity,ScopeMapVersions}.php`, `Matrix/Events/RoleMatrixCompiled.php`, `Matrix/Internal/{ActiveEntityFilter,DatabaseRoleMatrixCompiler,MatrixValidator,ScopeMapVersion}.php`, `Matrix/Laravel/MatrixPortBindings.php`.
- **CRUD ролей на `aut_*` (13):** `Roles/{DirectGrants,RoleAdministration}.php`, `Roles/Data/{RoleMatrixEntry,RoleView}.php`, `Roles/Internal/{DatabaseDirectGrants,DatabaseRoleAdministration,RoleCloner,SystemRoleMutationScope}.php`, `Roles/Internal/Models/{Role,RoleAssignment,RoleMatrixRow}.php`, `Roles/Laravel/{RoleMatrixData,SystemRoleImmutable}.php`.
- **Связующий клей `aut_*` (4):** `Enums/Scope.php`, `Extend/Internal/PermissionsMerger.php`, `Internal/{AccessSchemaSets,AccessModuleReferences}.php`.

### СОХРАНЯЮТСЯ / ПЕРЕРАБАТЫВАЮТСЯ (~18–20 файлов):
| Файл (`CoreX\Access\`) | Назначение |
|---|---|
| `AccessServiceProvider.php`, `Laravel/{AccessBindingsRegistrar,AccessIntegrationRegistrar,AuthOptions}.php` | Прямой биндинг на `AzGuard\AzGuard` |
| `Principal.php`, `Enums/PrincipalKind.php` | 6 видов: `Staff`, `Customer`, `Guest`, `ApiKey`, `Service`, `AiAgent` |
| `GuestPrincipal.php` | Единственный неизменяемый гостевой субъект |
| `Data/AccessDecision.php` | Тринарный `#[\NoDiscard]` (`Allow`, `Deny`, `NotFound`) |
| `Contracts/AccessChecker.php` + `Access/Internal/PanelAccessChecker.php` | Прямой делегат в `AzGuard::panel()` без `MatrixPanel` |
| `Access/Internal/CoreXAccessContextMapper.php` | `Principal` + `ExecutionContext` → `AzGuard\Kernel\Identity\{SubjectRef,AccessScope,TenantRef,AssignmentScopeRef}` |
| `Access/Internal/ScopedFieldPolicy.php` (alias `FieldAccessProjector`) | Пересечение прав поля и `ScopeDimension` |
| `Laravel/ScopeResolver.php` | Адаптер видимости строк поверх `azguard/scopes` |
| `Laravel/PrincipalIdentity.php` | Конвертация субъекта |
| `Sources/ModuleManifestPermissionSource.php` | Поставляет права из `WithPermissions` в `AzGuard\Sources\Source` |
| `Data/RecordContext.php`, `Exceptions/{ExactVisibilityUnavailable,ScopeCapabilityMismatch}.php` | Базовые DTO и исключения |

## 3. `core/operations` (205 файлов из upstream `corex`)

- **Заменить:** `Invocation/Laravel/AuthenticatedOperationContext.php` → `OperationContext` (`Principal`, `ScopeDimension`, `Locale`, `Channel`, `ExecutionMode::Full | LocalFastRead`).
- **Жёсткое правило:** в `LocalFastRead` `default-deny` НЕ отключается; запрещены `overrideAccess`/`isAdminBypass`.
- **Идемпотентность:** `Idempotency/Internal/SqlIdempotencyStore.php` реализует IETF draft-09 (`409 idempotency_in_progress`, `422 idempotency_payload_mismatch`, `Idempotent-Replayed: true`).
- **OpenAPI:** `OpenApi/Internal/OpenApiDocumentGenerator.php` выпускает 2 раздельных спека: `public` (`/api/v1`) и `admin` (`/api/admin/v1`).

## 4. `core/tools` (29 файлов из upstream `corex`, MCP `2025-11-25`)

- **Переиспользуемые классы:** `Mcp/Laravel/McpToolEndpoint.php`, `Internal/{CompiledToolCatalogue,GuardedToolInvoker,ReadOnlyToolExecutionGuard,OpisToolSchemaValidator,ToolSectionCompiler}.php`.
- **Доработки v2:**
  1. `Attributes/McpExposure.php` (`#[McpExposure]` + `ToolAnnotations`: `readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`) — без атрибута операция скрыта от MCP.
  2. `Internal/AiAgentPolicyGuard.php` — безусловный `403 ai_action_forbidden` для категорий `publish`, `delete`, `force_delete`, `manage_roles`, `manage_secrets`, `manage_billing`, `install_extension`.
  3. `Mcp/Laravel/ElicitationUrlIssuer.php` — URL-mode Elicitation на защищённую форму `ApprovalBatch` в `/admin`.
  4. Перевести `McpToolEndpoint` с `AuthenticatedOperationContext` на `OperationContext` и писать `agent_client_id` + `delegating_user_id` в `sys_audit_log`.

## 5. Остальные пакеты `core/*`
- `core/custom-fields` (95 ф.): добавить `scope_id`, `FieldVisibility`, `GIN (jsonb_path_ops)`, экспорт JSON Schema.
- `core/intl` (82 ф.): разделить `LocaleContext`/fallback (eager) и `brick/money`/валюты/территории (`DeferrableProvider`).
- `core/search` (103 + 6 + 9 = 118 ф.): поглотить `search-custom-fields` и `search-intl` в `src/Integration/{CustomFields,Intl}/`; обязательные `scope_id`, `locale`, `visibility`.
- `core/search-meilisearch` (12 ф.): подписанные Meilisearch Tenant Tokens.
- `core/notifications` (65 ф.): `scope_id` во всех записях `ntf_*`.
- `core/webhooks` (50 ф.): Standard Webhooks HMAC-SHA256 + circuit breaker + replay.
- `core/import-export` (55 ф.): плоский CSV/XLSX с `field_visibility_profile`.
- `core/scheduler` (15 ф.): перенесён из upstream (`sys_wakeup_requests`).
- `core/workflow` (30 ф.): перенесён из upstream + `ApprovalBatch` (`sys_workflow_approvals`).
- `core/tenancy` (212 ф.): **строго SaaS-only** поверх `tenant/postgres`.
