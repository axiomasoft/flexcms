# K05 · Единые операции `core/operations`, OpenAPI и безопасность MCP `core/tools`

- **Версия:** 2.0 · **Владелец:** `core/operations` (205 ф.) + `core/tools` (29 ф.)
- **ADR:** [ADR-004](../../adr/ADR-004-corex-operations-unified-api-and-mcp-security.md)
- **Эталонный вектор:** [operation-and-mcp.json](../../golden-vectors/operation-and-mcp.json)
- **Маршруты:** [J07](../../journeys/J07-operations-api-idempotency-and-mcp.md)
- **Фазы:** [P01](../../phases/P01.md), [P03](../../phases/P03.md)

## 1. Контракт `OperationContext` и паритет каналов

Одна и та же зарегистрированная операция `CoreX\Operations\Definition\Data\Operation` обслуживает `Web`, `HttpApi`, `AdminUi`, `Cli`, `Queue` и `Mcp`:
- **Вход:** `OperationContext(Principal, ScopeDimension, Locale, Channel, ExecutionMode: Full | LocalFastRead)` + типизированный DTO.
- **`LocalFastRead`:** пропускает HTTP-парсинг и запись квитанции идемпотентности для pure-чтения внутри PHP/Blade, но **никогда не отключает `default-deny` авторизацию и фильтрацию видимости полей**.
- **Выход:** типизированный DTO либо RFC 9457 `application/problem+json`.
- **OpenAPI:** два раздельных файла (`public` для `/api/v1`, `admin` для `/api/admin/v1`), генерируемых из одного `OperationRegistry`.

## 2. Идемпотентность HTTP API (IETF `Idempotency-Key` draft-09)

Поверх `sys_api_idempotency` с уникальным ключом `(tenant_id, scope_id, principal_key, operation_id, idempotency_key)`:

| Сценарий | HTTP | Заголовок / `code` | Поведение |
|---|---:|---|---|
| Первый валидный запрос | `200`/`201` | — | Фиксирует результат + `request_hash` (SHA-256 канонического JSON) |
| Повтор с тем же ключом и тем же `request_hash` (завершён) | Сохранённый код | `Idempotent-Replayed: true` | Возвращает сохранённый ответ без повторного эффекта |
| Повтор во время выполнения первого запроса | `409` | `idempotency_in_progress` | Повторный вызов запрещён |
| Повтор с тем же ключом и другим payload | `422` | `idempotency_payload_mismatch` | Отказ до вызова обработчика |
| Отсутствует обязательный ключ на мутации | `400` | `missing_idempotency_key` | Отказ до вызова обработчика |

*(Для торговой команды `ConfirmedCheckout` действует собственный контракт [K09](K09-flexstore-checkout-and-signed-outbox.md): `409 idempotency_conflict`.)*

## 3. Безопасность MCP (`core/tools`, протокол `2025-11-25`)

1. **Строгий opt-in:** инструмент появляется в `tools/list` только при наличии атрибута `#[McpExposure]` и заполненных `ToolAnnotations` (`readOnlyHint`, `destructiveHint`, `idempotentHint`, `openWorldHint`).
2. **Серверный стоп-лист для `PrincipalKind::AiAgent`:**
   - Категории `publish`, `delete`, `force_delete`, `manage_roles`, `manage_secrets`, `manage_billing`, `install_extension` → безусловный `403 ai_action_forbidden` **даже если делегирующий пользователь — администратор**.
3. **URL-mode Elicitation:** для операций с эффектом публикации/изменения данных AI-агент создаёт черновик или `ApprovalBatch` (`sys_workflow_approvals`) и получает URL защищённого экрана подтверждения в `/admin`. Подтверждение в тексте чата **не принимается**.
4. **Двухидентификаторный аудит:** каждая запись `sys_audit_log` от `AiAgent` обязана содержать `agent_client_id` И `delegating_user_id` (`agentClientId@userId`), контролируется CHECK-ограничением БД.
