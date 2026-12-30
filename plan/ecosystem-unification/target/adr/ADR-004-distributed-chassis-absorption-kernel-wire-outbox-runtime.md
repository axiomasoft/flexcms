# ADR-004: Поглощение шасси (`kernel`, `wire`, `outbox`, `runtime`, `testing`)

- **Статус:** Принято (`D02`, `D09` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K05](../specs/contracts/K05-kernel-wire-and-pg17-19-compat.md), [K06](../specs/contracts/K06-dual-mode-outbox-and-intent-worker.md), [K07](../specs/contracts/K07-runtime-bootstrap-and-hygiene.md)
- **Связанные спецификации:** [DISTRIBUTED-CHASSIS-MAP.md](../DISTRIBUTED-CHASSIS-MAP.md)
- **Связанные фазы:** [P02](../phases/P02.md), [P04](../phases/P04.md), [P05](../phases/P05.md), [P11](../phases/P11.md)

## Контекст

Нейтральные MIT-пакеты `flexcrm/packages/{kernel,wire,outbox,runtime,testing}` переносятся в `flexcms/core/*`. Аудит Opus #2 выявил: блокировку `TenantSqlTransaction` за PgBouncer transaction pooling (PID drift poisoning), отсутствие lease/ordering/dedup в `ClassicOutboxDriver`, отсутствие `lease_epoch` fencing token в `integration.intents` и 4 блокера `CellBootstrap` в `Classic`.

## Решение

1. Перенести 5 пакетов в `flexcms/core/{kernel,wire,outbox,runtime,testing}` с сохранением всех инвариантов `S01`–`S06`, `S17`.
2. `TenantSqlTransaction`: добавить **`strictBackendAffinity`** (`true` только в `distributed` без transaction pooler; `false` в `classic`/PgBouncer).
3. `ClassicOutboxDriver` (`sys_outbox_events`): добавить `ordering_key`, `seq`, `lease_owner`, `lease_expires_at`, head-of-stream `FOR UPDATE SKIP LOCKED`, reaper-индекс, retention purge и дедупликацию потребителя **`sys_outbox_receipts`**. `afterCommit`-пуш — строго wakeup hint.
4. `integration.intents`: `effect_id uuid UNIQUE`, `operation_name`, **`lease_epoch bigint`** fencing token (`S06`), claim-индекс `(state, lease_until)`.
5. `AppBootstrap`: `ContextRequestBoundary` по топологии; lock-хранилище scheduler по умолчанию `database` в `Classic`; RFC 9457 только для API/Wire-маршрутов; тест коллизии `appId` (`a-b` vs `a_b`).

## Последствия

- **Плюсы:** боевая надёжность обоих контуров (shared hosting и Zero-Trust cloud).
- **Цена:** единый аудит PG 19-синтаксиса до `P04`.
