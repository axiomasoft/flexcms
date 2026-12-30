# Карта классов 03: `core/wire` и `core/outbox`

> См. [ADR-004](../../adr/ADR-004-distributed-chassis-absorption-kernel-wire-outbox-runtime.md), [ADR-009](../../adr/ADR-009-php85-86-and-pg17-19-dual-compatibility-contract.md), [K05](../contracts/K05-kernel-wire-and-pg17-19-compat.md), [K06](../contracts/K06-dual-mode-outbox-and-intent-worker.md), [P04](../../phases/P04.md).

## 1. `core/wire` (`FlexCMS\Wire\`) — **без `PgServerVersion`!**

| Класс | Ключевое изменение |
|---|---|
| `FlexCMS\Wire\Server\WireCommandStore` | Шаблон `<app>_wire_commands` с InitPlan RLS и `expires_at`. **Один переносимый PG 17+ SQL:** `INSERT ... ON CONFLICT DO NOTHING RETURNING` + `SELECT ... FOR NO KEY UPDATE` (до 2 повторов при конкурентном purge). Purge берёт lock `hashtextextended(key, 6051)`. |
| `FlexCMS\Wire\Client\WireClient` | `#[\NoDiscard]`, принимает `OperationContext->deadline` (`WireDeadlineBudget`). |
| `FlexCMS\Wire\Signing\*`, `Testing\*` | Перенос 1-в-1 (JCS, HMAC-SHA256, replay fence, `ContractDouble`, `DoubleServer`). |

## 2. `core/outbox` (`FlexCMS\Outbox\`)

| Класс | Режим | Назначение |
|---|---|---|
| `Contracts\EventPublisherInterface` | Оба | Запись события строго внутри транзакции |
| `Classic\ClassicOutboxDriver` | `classic` | `sys_outbox_events` (`ordering_key`, `seq`, `lease_owner`, `lease_expires_at`, head-of-stream `SKIP LOCKED`, reaper-индекс, purge) + дедупликация **`sys_outbox_receipts`** |
| `Classic\ClassicOutboxDispatcher` | `classic` | `afterCommit`-пуш строго как wakeup hint (источник правды — условный claim!) |
| `Writer\OutboxWriter`, `DirtySet\*`, `Consumer\*` | `partitioned-pg` | Дневные партиции `integration.{events,deliveries}`, `SECURITY DEFINER`, DirtySet, `FencedConsumer` |
| `Intent\IntentWorker` | Оба | `effect_id uuid UNIQUE`, `operation_name`, **`lease_epoch bigint`** fencing token (`WHERE lease_epoch = :e`) |

## 3. Удаляемое
- `core/foundation/src/Outbox/*`, `sys_outbox_messages`, `sys_inbox_messages` (`P04`).
- `OutboxDispatcher` в `flexstore` (`P09`).
