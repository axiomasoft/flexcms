# J04: Прозрачный `OperationBus` (`local` vs `wire`)

- **Контракты:** `K04` · **Эталон:** [topology-routing-manifest.json](../golden-vectors/topology-routing-manifest.json) · **Фазы:** `P05`, `P11`, `P14`

## Пошаговый сценарий
1. Запустить один и тот же `SubmitLeadHandler` с `flex-topology.php` в режиме `local` (`LocalBusTransport`).
2. Перекомпилировать `flex-topology.php` в режим `wire:crm` (`WireBusTransport` + `DoubleServer`).
3. Повторить вызов с тем же `input` и `idempotencyKey`, сверить идентичность результата и RFC 9457 ошибок.

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Вызов `wire:` внутри DB transaction | `DB::transaction(...)` | `WireInTransactionException` | Сетевой I/O в транзакции |
| Неизвестный `operationId` | `unknown.op` | `503 topology_route_unavailable` | Тихий fallback |
| `AiAgent` вызывает `publish` | `PrincipalKind::AiAgent` | `403 ai_action_forbidden` | Обход политики AI |

## Пороги приёмки
- `0` изменений кода вызывающего модуля при переключении `local ↔ wire`.
