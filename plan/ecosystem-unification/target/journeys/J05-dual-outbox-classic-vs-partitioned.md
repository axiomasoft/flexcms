# J05: Двухрежимный `core/outbox` (`classic` vs `partitioned-pg`) и `IntentWorker`

- **Контракты:** `K06` · **Эталон:** [topology-routing-manifest.json](../golden-vectors/topology-routing-manifest.json) · **Фазы:** `P04`, `P11`, `P14`

## Пошаговый сценарий
1. Проверить запись события в режиме `classic` (`sys_outbox_events`) внутри транзакции и доставку `afterCommit`.
2. Проверить запись события в режиме `partitioned-pg` (`integration.{events,deliveries}`), lease-fencing `FencedConsumer` и изоляцию ошибки одного тенанта (`TenantQuarantinePolicy`).
3. Проверить `IntentWorker` при обрыве связи: статус остаётся `uncertain` до явной сверки по `operation_id`.

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Публикация вне транзакции | `transactionLevel() === 0` | `OutboxTransactionRequiredException` | Потеря атомарности |
| Сбой сети в середине `IntentWorker` | Timeout `Wire` | Состояние `uncertain`, без слепого повтора | Двойной эффект |

## Пороги приёмки
- `0` потерянных событий при rollback; `MAX_ATTEMPTS = 12` с `EqualJitterBackoff`.
