# ADR-003: Три глобальные топологии и честный `OperationBus` с `BusInTransactionGuard`

- **Статус:** Принято (`D05` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K04](../specs/contracts/K04-location-transparent-operation-bus.md), [K07](../specs/contracts/K07-runtime-bootstrap-and-hygiene.md)
- **Связанные спецификации:** [TAXONOMY-AND-TOPOLOGY.md](../TAXONOMY-AND-TOPOLOGY.md)
- **Связанные фазы:** [P05](../phases/P05.md), [P13](../phases/P13.md), [P14](../phases/P14.md)

## Контекст

Аудит Opus #2 выявил два дефекта location transparency в черновике: (1) вызов внутри открытой транзакции БД работал в `local` и взрывался `WireInTransactionException` в `distributed`; (2) `local` использовал `LocalOperationExecutor`/`SqlIdempotencyStore`, а `distributed` — `OperationPipeline`/`WireCommandStore` с разными хэшами и семантикой ошибок.

## Решение

1. Задать `RuntimeTopology` (`classic`, `modular-box`, `distributed`) **глобально на инсталляцию** (`bootstrap/cache/flex-topology.php`, 0 `Closure`).
2. **Один `OperationContext`** (scalar-only в `core/sdk`, с deadline) и **один `OperationPipeline`** (`Tx0 → Tx1 → Tx0-post`). `LocalOperationExecutor` оборачивает `OperationPipeline`.
3. **`BusInTransactionGuard`:** запрещает `OperationBus::dispatch()` при `transactionLevel() > 0` **во всех топологиях** (`bus_in_transaction`). Escape hatch — явный `#[AllowInTransaction]`, который `TopologyCompiler` принимает только если цель гарантированно `local` во всех профилях.
4. Вход — строго `JsonSchemaValueObject`; отсутствие обязательного ключа идемпотентности возвращает единый `422 missing_idempotency_key` в обоих транспортах.
5. В `modular-box` `LocalOperationExecutor` на каждом межмодульном хопе открывает транзакцию с `SET LOCAL ROLE <prefix>_runtime` и свежими GUC (`S08`).

## Последствия

- **Плюсы:** код, зелёный в `classic`, гарантированно не взорвётся при переходе в `distributed`.
- **Цена:** обязательная явная граница Tx0 перед вызовом `OperationBus`.
