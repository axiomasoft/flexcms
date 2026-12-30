# Карта поглощения распределённого шасси `flexcrm/packages/*` в `flexcms/core/*`

5 из 6 пакетов `flexcrm/packages/` (`kernel`, `wire`, `outbox`, `runtime`, `testing`) — это MIT-лицензированное, нейтральное к домену шасси (`NoS17BusinessLiteralsInPackagesRule`). Шестой (`sdk`) делится на Ring-1 `flexcms/sdk` и CRM-контракты в `flexcrm/modules/crm/Sdk`.

## 1. Общая таблица переноса

| Источник (`flexcrm`) | Цель (`flexcms` / `flexcrm`) | Composer | Namespace | Фаза |
|---|---|---|---|---|
| `packages/sdk` (универсальное ядро) | `flexcms/core/sdk` | `flexcms/sdk` | `FlexCMS\Sdk\` | `P02` |
| `packages/sdk` (CRM-домен: `Vertical*`, `Federated*`, `FinanceDocument*`, `VatRateCode`, `DiscussionProfile`, `DriveProfile`) | `flexcrm/modules/crm/Sdk` (не в `packages/`, соблюдает `S17`!) | `flexcrm/crm-sdk` | `FlexCrm\Sdk\` | `P11` |
| `packages/kernel` (60 симв.) | `flexcms/core/kernel` | `flexcms/kernel` | `FlexCMS\Kernel\` | `P02` |
| `packages/testing` (13 симв., без `VerticalComplianceSuite`) | `flexcms/core/testing` | `flexcms/testing` | `FlexCMS\Testing\` | `P02` |
| `packages/wire` (40 симв.) | `flexcms/core/wire` | `flexcms/wire` | `FlexCMS\Wire\` | `P04` |
| `packages/outbox` (61 симв.) | `flexcms/core/outbox` | `flexcms/outbox` | `FlexCMS\Outbox\` | `P04` |
| `packages/runtime` (61 симв.) | `flexcms/core/runtime` | `flexcms/runtime` | `FlexCMS\Runtime\` | `P05` |

## 2. Критические исправления после аудита Opus #2

### 2.1 Единый переносимый SQL PG 17+ в `WireCommandStore` (без `PgServerVersion`!)
- Вместо ветвления по `server_version_num` и опасного `WeakMap<PDO, int>` (ломающегося за PgBouncer transaction pooling и rolling upgrade 17→19) используется **один** переносимый SQL-путь, валидный на **PG 17, 18 и 19**:
  1. Проверка `transactionLevel() === 1` + (в тестах/debug) `SHOW transaction_isolation = 'read committed'`.
  2. `INSERT INTO <app>_wire_commands (...) VALUES (...) ON CONFLICT (...) DO NOTHING RETURNING ...`.
  3. При 0 строк: `SELECT ... FOR NO KEY UPDATE` и вызов `$this->replay($row, $call)` (при 0 строк из-за конкурентного purge — до 2 повторов вставки).
  4. Retention purge берёт тот же advisory lock `hashtextextended(key, 6051)`.
- Конструктор принимает шаблон `<app>_wire_commands` (соответствует регулярке `[a-z][a-z0-9_]{0,48}_wire_commands`), `json` сохраняется без изменений, добавляются InitPlan RLS (`{{account_guc}}`), `expires_at` + индекс и `CHECK (response_status BETWEEN 100 AND 599)`.
- **Grep-гейт до `P04`:** сканировать переносимые пакеты на `DO SELECT`, `WITH (OLD`, `uuidv7(`, virtual generated columns, `WITHOUT OVERLAPS`, `NOT ENFORCED`.

### 2.2 Дружелюбность к PgBouncer в `TenantSqlTransaction`
- В `TenantSqlTransaction` добавляется флаг **`strictBackendAffinity`** (`true` только в `distributed` без transaction pooler; `false` в `classic` и за PgBouncer transaction pooling, чтобы смена backend PID между транзакциями не отравляла PDO).

### 2.3 Единый стек операций и честный `BusInTransactionGuard`
- **Один `OperationContext`** (scalar-only, в `core/sdk`, содержит deadline для `WireDeadlineBudget`); прежний `core/operations/OperationContext` становится тонким адаптером и удаляется.
- **Один `OperationPipeline`** (`Tx0 → Tx1 → Tx0-post`); `LocalOperationExecutor` оборачивает его, используя единые правила `IdempotencyPolicy` (`422 missing_idempotency_key` в обоих транспортах).
- Вход строго **`JsonSchemaValueObject`** (zero-float).
- **`BusInTransactionGuard`:** запрещает `OperationBus::dispatch()` при `transactionLevel() > 0` **во всех топологиях** (`bus_in_transaction`). Исключение `#[AllowInTransaction]` принимается `TopologyCompiler` только если цель имеет маршрут `local` во всех профилях.

### 2.4 Усиленный `core/outbox`
- **`ClassicOutboxDriver`** (`sys_outbox_events`): `ordering_key`, `seq bigint GENERATED ALWAYS AS IDENTITY`, `lease_owner`, `lease_expires_at`, head-of-stream `FOR UPDATE SKIP LOCKED` claim, reaper-индекс `WHERE status = 'processing'`, retention purge и таблица дедупликации потребителя **`sys_outbox_receipts (consumer, event_id) PK`** (замена удалённой `sys_inbox_messages`). `afterCommit`-пуш в очередь — строго wakeup hint!
- **`integration.intents`**: `effect_id uuid NOT NULL UNIQUE`, `operation_name` (не `operation_id`), fencing-токен **`lease_epoch bigint NOT NULL DEFAULT 0`** (`WHERE lease_epoch = :e` — `S06`), claim-индекс `(state, lease_until)`.

### 2.5 SDK `ModuleContract` и `AppBootstrap` для `Classic`
- Интерфейс в `flexcms/sdk` называется **`ModuleContract`** (нет коллизии с `Packman\...\ModuleManifest`), сохраняет **`serviceProviderClass()`**, `homeApp()` (подсказка, а не `appSlot()`), `slotContributions()` и `adminAssets()`. В `flexcrm/modules/crm/Sdk` остаётся адаптер `CellModuleManifest` с `cellId()`.
- `AppBootstrap`:
  - `ContextRequestBoundary` включается по топологии (не падает в `Classic`);
  - lock-хранилище scheduler по умолчанию `database` в `Classic` (Redis не обязателен);
  - RFC 9457 `ProblemExceptionHandler` ограничивается API/Wire-маршрутами (не ломает HTML-страницы Filament/Livewire!);
  - нормализация `appId == cellId` сохраняется + тест коллизии (`a-b` vs `a_b`).
