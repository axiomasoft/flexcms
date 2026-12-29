# ADR-004: Единые операции `core/operations`, API и безопасность MCP `core/tools`

- **Статус:** Принято (v2)
- **Связанные контракты:** [K05](../specs/contracts/K05-operations-idempotency-and-mcp.md)
- **Связанные спецификации:** [02-core-context-access-ops-tools.md](../specs/classes/02-core-context-access-ops-tools.md), [01-core-access-tenant-control.md](../specs/ddl/01-core-access-tenant-control.md)
- **Связанные маршруты:** [J07](../journeys/J07-operations-api-idempotency-and-mcp.md)
- **Связанные фазы:** [P01](../phases/P01.md), [P03](../phases/P03.md)

## Контекст

В локальном `extra/corex/packages/` отсутствуют два критических уже готовых пакета upstream `corex`:
- **`corex/operations` (205 файлов)** — реестр операций, `SqlIdempotencyStore` (`sys_api_idempotency`), `BulkOperations` (`sys_api_bulk_operations`), `sys_api_budget_*`, `OpenApiDocumentGenerator`, `ProblemProjection`.
- **`corex/tools` (29 файлов)** — `ToolCatalogue`, `GuardedToolInvoker`, `ReadOnlyToolExecutionGuard`, `OpisToolSchemaValidator`, готовый **`McpToolEndpoint`** (протокол **`2025-11-25`**).

Без них в `flexcms` каждый модуль плодит собственные контроллеры, ручную валидацию, дублирующиеся правила доступа и не имеет единой поверхности API/MCP.

## Решение

1. **Перенести реальные `corex/operations` и `corex/tools` в `core/operations` и `core/tools` в [P01](../phases/P01.md).** GraphQL **отклонён** окончательно.
2. **Расширить `core/operations` с `AuthenticatedOperationContext` до `OperationContext`:**
   - Поля `OperationContext`: `Principal` (6 видов: `Staff`, `Customer`, `Guest`, `ApiKey`, `Service`, `AiAgent`), `ScopeDimension(tenantId, scopeType, scopeId)`, `Locale`, `Channel` (`Web`, `HttpApi`, `AdminUi`, `Cli`, `Queue`, `Mcp`), `ExecutionMode` (`Full` | `LocalFastRead`).
   - **Неотключаемый `default-deny` даже в `LocalFastRead`:** чтение без политики отклоняется; флаги `overrideAccess: true` или `isAdminBypass` запрещены архитектурным тестом.
   - **IETF `Idempotency-Key` (draft-09) поверх `sys_api_idempotency`:**
     - Повтор с тем же ключом и идентичным каноническим SHA-256 → возврат сохранённого ответа + `Idempotent-Replayed: true`.
     - Повтор с тем же ключом во время выполнения первого запроса → `409 Conflict` (`idempotency_in_progress`).
     - Повтор с тем же ключом и другим payload → `422 Unprocessable Content` (`idempotency_payload_mismatch`) — для HTTP v1 API (в торговом `ConfirmedCheckout` сохраняется контракт [K09](../specs/contracts/K09-flexstore-checkout-and-signed-outbox.md): `409 idempotency_conflict`).
   - **Раздельные OpenAPI-документы:** `public` (`/api/v1`) и `admin` (`/api/admin/v1`), генерируются из одного реестра `OperationRegistry` через `OpenApiDocumentGenerator`.
3. **Защищённый MCP поверх реального `core/tools` (`McpToolEndpoint`, протокол `2025-11-25`):**
   - **Строгий opt-in:** операция видна через MCP только при наличии атрибута `#[McpExposure]` и `ToolAnnotations` (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`).
   - **Серверный жёсткий запрет для `PrincipalKind::AiAgent`:** операции категорий `publish`, `delete`, `force_delete`, `manage_roles`, `manage_secrets`, `manage_billing`, `install_extension` безусловно возвращают `403 ai_action_forbidden` даже при наличии роли у владельца токена.
   - **URL-mode Elicitation:** чувствительные подтверждения (черновик → `ApprovalBatch`) никогда не запрашиваются через текст чата; сервер возвращает ссылку на защищённую форму подтверждения в `/admin`.
   - **Двухидентификаторный аудит:** каждая запись `sys_audit_log` от `AiAgent` сохраняет `agent_client_id` и `delegating_user_id` (`agentClientId@userId`).

## Последствия

- **Плюсы:** переиспользование 234 готовых файлов из upstream `corex`, единый канал PHP/HTTP/Admin/CLI/MCP с идентичными правами и валидацией, защита от неконтролируемых действий AI-агентов.
- **Цена:** обязательная адаптация тестов `operations` и `tools` с Pest 5 на PHPUnit 12 в [P01](../phases/P01.md) и обновление `McpToolEndpoint` с `AuthenticatedOperationContext` на `OperationContext` в [P03](../phases/P03.md).
