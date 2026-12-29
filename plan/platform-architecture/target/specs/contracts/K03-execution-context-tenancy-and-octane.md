# K03 · `ExecutionContext`, `tenant/postgres` и изоляция Octane

- **Версия:** 2.0 · **Владелец:** `core/core` (`CoreX\Context\`) поверх `extra/vendors/tenant`
- **ADR:** [ADR-008](../../adr/ADR-008-unified-identity-access-azguard-and-tenancy.md)
- **Эталонный вектор:** [execution-context.json](../../golden-vectors/execution-context.json)
- **Фазы:** [P03](../../phases/P03.md), [P04](../../phases/P04.md)
- **Маршруты:** [J03](../../journeys/J03-shared-sections-visual-editor-and-octane.md), [J06](../../journeys/J06-azguard-admin-rbac-and-isolation.md)

## 1. Структура `ExecutionContext`

```json
{
  "installationId": "01950000-0000-7000-8000-000000000001",
  "tenantId": "01950000-0000-7000-8000-000000000010",
  "isolationMode": "single",
  "scope": {
    "tenantId": "01950000-0000-7000-8000-000000000010",
    "scopeType": "site",
    "scopeId": "01950000-0000-7000-8000-000000000100"
  },
  "locale": "ru",
  "channel": "web",
  "restoreEpoch": "0000000000000000000000000000000000000000000000000000000000000001"
}
```

## 2. Матрица режимов `config/corex-context.php` (решение A4)

| Профиль | `Tenant\Enums\IsolationMode` | `core/tenancy` | Механизм изоляции БД |
|---|---|:---:|---|
| `single_site` | `IsolationMode::Single` | Нет | 0 SQL overhead; одна установка, один сайт |
| `multi_site` | `IsolationMode::Single` | Нет | 0 SQL overhead; логическое разделение по `S = (installation_id, site_id)` и `azguard/scopes` |
| `saas` | `IsolationMode::Tenant` | **Да** | Реальный `tenant/postgres` (schema/DB-per-tenant, `SchemaSearchPath` с `pg_temp` последним, `RuntimePostgresBindingVerifier` с Ed25519 маршрутом и `public.tenant_binding`) |
| control-plane | `IsolationMode::Central` | — | Независимый кластер `control` (`corex_scope_routes`, `corex_scope_tickets`, `corex_provider_observations`) |

## 3. Жёсткий контракт Octane и очередей

1. **Вход/выход:** `ExecutionContextRunner::run()` всегда восстанавливает `FrameToken` внутри `try/finally`. Неподтверждённое восстановление останавливает воркер.
2. **Обязательная очистка состояния Laravel/Octane** на событиях `RequestReceived`, `RequestTerminated`, `WorkerErrorOccurred`, `OperationTerminated`:
   - `DB::forgetRecordModificationState()`.
   - Сброс `ExecutionContext`, `Principal`, кэшей прав `AzGuard` текущего запроса.
3. **Очереди:** `Context::dehydrating()` / `hydrated()` передают только скалярную проекцию `(installationId, tenantId, scopeType, scopeId, locale, channel, restoreEpoch)`. По завершении job контекст переводится в `UnboundContext`. Если `restoreEpoch` job отличается от `sys_installations.restore_epoch` → задание отклоняется (`stale_epoch_job`).
4. **Ключи кэша:** строго `t:{tenant}:s:{scope}:l:{locale}:c:{channel}:{suffix}`. Использование `octane` (Swoole table) cache store для контекстных данных **запрещено**.
5. **Streaming-ответы:** `ContextRequestBoundary::handle()` в `tenant/laravel` бросает `TenantFailure('unsupported_capability')` на `StreamedResponse`/`BinaryFileResponse` — для потоковых ответов использовать `send()` либо `X-Accel-Redirect` (Nginx).
