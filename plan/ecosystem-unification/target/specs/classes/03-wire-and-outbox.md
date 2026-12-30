# Карта классов 03: `core/wire` и `core/outbox` (v3.2)

> См. [ADR-004](../../adr/ADR-004-distributed-chassis-absorption-kernel-wire-outbox-runtime.md), [ADR-009](../../adr/ADR-009-php85-86-and-pg17-19-dual-compatibility-contract.md), [K05](../contracts/K05-kernel-wire-and-pg17-19-compat.md), [K06](../contracts/K06-dual-mode-outbox-and-intent-worker.md), [P04](../../phases/P04.md).

## 1. `core/wire` (`FlexCMS\Wire\`) — **без `PgServerVersion`!**

| Класс | Ключевое изменение |
|---|---|
| `FlexCMS\Wire\Server\WireCommandStore` | Шаблон `<app>_wire_commands` (`incarnation varchar(128)`, `input_hash varchar(96) ~ '^jcs-sha256-v1:[0-9a-f]{64}$'`, `expires_at` из `$retentionSeconds`). Сохраняет API (`tryLock`/`observeReplay`/`remember`/`lockKey`/`usesSharedControlDatabase`/`schemaSql` + `WireReplayRace`) + **`purge(int $limit): int`** (lock `hashtextextended(key, 6051)`). **Один PG 17+ SQL:** `INSERT ... ON CONFLICT DO NOTHING RETURNING` + `SELECT ... FOR NO KEY UPDATE`. |
| `FlexCMS\Wire\Client\WireClient` | `#[\NoDiscard]`, принимает `OperationContext->deadline` (`WireDeadlineBudget`). |
| `FlexCMS\Wire\Signing\*`, `Testing\*` | Перенос 1-в-1 (JCS, HMAC-SHA256, replay fence, `ContractDouble`, `DoubleServer`). |

## 2. `core/outbox` (`FlexCMS\Outbox\`)

| Класс | Действие | Режим | Назначение |
|---|---|---|---|
| `Contracts\EventPublisherInterface` | Перенос | Оба | Запись события строго внутри транзакции |
| `Classic\ClassicOutboxDriver` | **Создать** | `classic` | `sys_outbox_events` (`ordering_key`, `seq`, `lease_owner`, `lease_expires_at`, head-of-stream `SKIP LOCKED`, reaper-индекс, purge) + дедупликация **`sys_outbox_receipts`** |
| `Classic\ClassicOutboxDispatcher` | **Создать** | `classic` | `afterCommit`-пуш строго как wakeup hint (источник правды — условный claim!) |
| `Writer\OutboxWriter`, `DirtySet\*`, `Consumer\*` | Перенос | `partitioned-pg` | Дневные партиции `integration.{events,deliveries}`, `SECURITY DEFINER`, DirtySet, `FencedConsumer`, таблицы **`effects`** и **`worker_leases`** (app `UuidV7` + `gen_random_uuid()`, 0 PG 18 `uuidv7()`) |
| `Intent\IntentWorker` | Перенос + переим. | Оба | 9-статусный `integration_intents` (`submitting`, `payload_jcs`, `idempotency_key`, `input_digest 'jcs-sha256-v1:'`), `effect_id uuid UNIQUE`, **`lease_epoch`** (переименован из `fencing_token` в таблице, 3 рутинах `*_intents_v1` и `IntentRecord`) |

## 3. Удаляемое (строго в `P09`, НЕ в `P04`!)
- `core/foundation/src/Messaging/*` (`SqlOutbox`, `SqlInbox`, `SqlOutboxRelay`, `PruneOutboxMessages`, `sys_outbox_messages`, `sys_inbox_messages`) — мигрируется в **`P09`** вместе со всеми ~20 потребителями (`PublishRelease`, `SubmitFormOperation`, `WebhookFanout`, `OutboxSchemaFacts`, `core/search`, `core/tenancy`).
- `OutboxDispatcher` в `flexstore` (`P09`).
