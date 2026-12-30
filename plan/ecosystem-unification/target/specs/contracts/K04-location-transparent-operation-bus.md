# K04: Прозрачная маршрутизация операций (`OperationBus`)

- **Версия:** 1.0 · **Владелец:** `flexcms/runtime`, `flexcms/operations` · **ADR:** [ADR-003](../../adr/ADR-003-three-deployment-topologies-and-location-transparent-bus.md)
- **Фазы:** [P05](../../phases/P05.md), [P13](../../phases/P13.md) · **Маршруты:** [J04](../../journeys/J04-operation-bus-local-vs-wire.md), [J10](../../journeys/J10-flexcrm-box-composable-with-cms-and-store.md)

## 1. Правила компиляции (`flex:topology:compile`)

- Вход: `config/topology.php` + скалярные манифесты `App`/`Module`.
- Выход: `bootstrap/cache/flex-topology.php` (0 `Closure`, только скалярные массивы).
- Каждый `operationId` (или префикс `<module>.*`) отображается ровно в один транспорт: `local` либо `wire:<appId>`.

## 2. Семантические гарантии

| Сценарий | `local` (`Classic` / Co-located) | `wire:<appId>` (`Distributed`) |
|---|---|---|
| Исполнитель | `LocalOperationExecutor` | `WireClient` → удалённый `WireKernel` |
| Проверка прав | `AccessChecker` (`AzGuard`) fail-closed | Подписанный контекст + проверка прав на целевой клетке |
| Идемпотентность | `SqlIdempotencyStore` (Draft-09) | `WireCommandStore` (advisory lock `6051` + JCS payload hash) |
| Вызов внутри открытой транзакции БД | Разрешено для read/local-only | **Жёсткий отказ** `WireInTransactionException` (`wire_in_transaction`) |
| Неизвестный маршрут | `topology_route_unavailable` (`503`) | `topology_route_unavailable` (`503`) |

## 3. Профиль AI-агента
Независимо от транспорта `AiAgentPolicyGuard` блокирует `publish`, `delete`, `force_delete`, `manage_roles`, `manage_secrets`, `manage_billing`, `install_extension` (`403 ai_action_forbidden`).
