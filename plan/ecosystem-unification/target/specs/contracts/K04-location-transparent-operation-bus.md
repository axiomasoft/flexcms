# K04: Прозрачная маршрутизация операций (`OperationBus`, v3.2)

- **Версия:** 1.2 · **Владелец:** `flexcms/runtime`, `flexcms/operations` · **ADR:** [ADR-003](../../adr/ADR-003-three-deployment-topologies-and-location-transparent-bus.md)
- **Фазы:** [P05](../../phases/P05.md), [P13](../../phases/P13.md) · **Маршруты:** [J04](../../journeys/J04-operation-bus-local-vs-wire.md), [J10](../../journeys/J10-flexcrm-box-composable-with-cms-and-store.md)

## 1. Правила компиляции (`flex:topology:compile`)

- Вход: `config/topology.php` + скалярные манифесты `App`/`Module`.
- Выход: `bootstrap/cache/flex-topology.php` (0 `Closure`, только скалярные массивы).
- Каждый `operationId` (или префикс `<module>.*`) отображается ровно в один транспорт: `local` либо **`wire:<appSlug>`** (единый ключ маршрута — `slug`, не UUID!).

## 2. Семантические гарантии и единая сигнатура

- Единая сигнатура: **`dispatch(OperationInvocation $invocation, ExecutionContext $exec, ?string $idempotencyKey = null)`** (`JsonSchemaValueObject` удалён; используется единый `OperationContext` из `core/sdk`).
- `OperationPipeline` **оборачивает** живые `DefaultOperationInvoker` / `IdempotentOperationInvoker`, не заменяя `#[Api(since: '1.0')]`.
- В `core/operations` интерфейс `OperationInvoker` перевязан на адаптер поверх `OperationBus` → MCP `GuardedToolInvoker` автоматически маршрутизирует через шину (вкл. `wire:*` и `BusInTransactionGuard`) без правок в `core/tools`.

| Сценарий | `local` (`Classic` / Co-located) | `wire:<appSlug>` (`Distributed`) |
|---|---|---|
| Исполнитель | `LocalOperationExecutor` | `WireClient` → удалённый `WireKernel` |
| Проверка прав | `AccessChecker` (`AzGuard`) fail-closed | Подписанный контекст + проверка прав на целевой клетке |
| Идемпотентность | `SqlIdempotencyStore` (Draft-09) | `WireCommandStore` (advisory lock `6051` + JCS payload hash) |
| Вызов внутри открытой транзакции БД | Разрешены read и вложенные `local` (savepoint); мутирующий без `#[AllowInTransaction]` → **`bus_in_transaction`** (`409`) | **Жёсткий отказ** **`bus_in_transaction`** (`409`, с полем `route`; `WireInTransactionException` удалён!) |
| Неизвестный маршрут | `topology_route_unavailable` (`503`) | `topology_route_unavailable` (`503`) |

## 3. Профиль AI-агента
Независимо от транспорта `AiAgentPolicyGuard` блокирует `publish`, `delete`, `force_delete`, `manage_roles`, `manage_secrets`, `manage_billing`, `install_extension` (`403 ai_action_forbidden`).
