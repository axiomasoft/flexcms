# J07 · `core/operations`, OpenAPI, IETF draft-09 и безопасность MCP

- **Контракты:** [K05](../specs/contracts/K05-operations-idempotency-and-mcp.md)
- **Эталон:** [operation-and-mcp.json](../golden-vectors/operation-and-mcp.json) · **Фаза:** [P03](../phases/P03.md)

## Пошаговый сценарий

1. Сгенерировать 2 раздельных OpenAPI-файла (`public` `/api/v1` и `admin` `/api/admin/v1`) из единого `OperationRegistry`.
2. Выполнить одну и ту же операцию чтения через PHP (`LocalFastRead`), HTTP API (`Full`) и MCP (`2025-11-25`) — сравнить JSON-проекцию и проверку прав.
3. Отправить мутацию с `Idempotency-Key`, повторить во время выполнения (параллельное соединение), повторить после завершения с тем же payload, затем с изменённым payload.
4. Отправить запрос от `PrincipalKind::AiAgent` на чтение черновика (с `#[McpExposure]`), на создание `ApprovalBatch` (проверить URL-mode Elicitation) и на запрещённую операцию `publish`.
5. Проверить запись в `sys_audit_log` для `AiAgent` (`agent_client_id` + `delegating_user_id`).

## Отрицательные контроли

| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| `LocalFastReadDefaultDeny` | Вызов без политики в `LocalFastRead` | `AccessDecision::Deny` | Обход `default-deny` |
| `IdempotencyRace409` | Параллельный повтор до завершения 1-го | `409 idempotency_in_progress` | Двойной эффект |
| `IdempotencyMismatch422` | Повтор с тем же ключом и иным payload | `422 idempotency_payload_mismatch` | Тихий возврат чужого ответа |
| `IdempotencyReplayHeader` | Точный повтор после завершения | `Idempotent-Replayed: true`, прежний ответ | Повторная мутация |
| `McpOptInOnly` | Операция без `#[McpExposure]` | Отсутствует в `tools/list` и `404/403` на `tools/call` | Неявная публикация API в MCP |
| `AiAgentForbiddenOps` | `AiAgent` с токеном админа вызывает `publish`/`delete`/`manage_roles` | `403 ai_action_forbidden` | Выполнение опасной операции |
| `AuditDualIdentity` | Вставка в `sys_audit_log` с `actor_kind='ai_agent'` без `agent_client_id` | CHECK-ограничение PG 17 отклоняет | Анонимный след AI |

## Пороги приёмки
- 100% паритет прав между PHP, HTTP v1 и MCP; 0 пересечений `admin`-эндпоинтов в `public` OpenAPI.
