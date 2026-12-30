# K06: Усиленный двухрежимный `core/outbox` и `IntentWorker` (`lease_epoch`)

- **Версия:** 1.2 · **Владелец:** `flexcms/outbox` · **ADR:** [ADR-004](../../adr/ADR-004-distributed-chassis-absorption-kernel-wire-outbox-runtime.md)
- **Фазы:** [P04](../../phases/P04.md), [P11](../../phases/P11.md) · **Маршруты:** [J05](../../journeys/J05-dual-outbox-classic-vs-partitioned.md)

## 1. Два драйвера за единым `EventPublisherInterface`

| Режим | Таблицы | Гарантии |
|---|---|---|
| `classic` *(**Создать** `ClassicOutboxDriver` в `P04`; старый `Messaging/*` мигрируется в `P09`)* | `sys_outbox_events` + **`sys_outbox_receipts`** | `ordering_key` + `seq`, `lease_owner`/`lease_expires_at`, head-of-stream `FOR UPDATE SKIP LOCKED`, reaper-индекс, retention purge, `afterCommit` = строго wakeup hint, дедупликация потребителя `(consumer, event_id)` |
| `partitioned-pg` | Дневные партиции `integration.{events,deliveries}` + 9-статусный `integration_intents` + **`effects`** + **`worker_leases`** | `SECURITY DEFINER`, DirtySet wakeup, `FencedConsumer` (`MAX_ATTEMPTS = 12`), **`lease_epoch`** (переименован из `fencing_token` в таблице, 3 рутинах `*_intents_v1` и `IntentRecord`) + `lease_token uuid` + `payload_jcs` + `input_digest 'jcs-sha256-v1:'` + `effect_id uuid UNIQUE` |

## 2. Непереговорные инварианты
- Запись события требует `transactionLevel() >= 1` (`OutboxTransactionRequiredException`).
- Сетевой I/O внутри транзакции запрещён (`OutboxIoInTransactionException`).
- Обновления `integration_intents` проверяют `WHERE lease_epoch = :e` (`S06`).
- Неопределённый удалённый исход остаётся в `uncertain` до сверки по `effect_id`.
