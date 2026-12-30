# J06: Паритетность `WireCommandStore` на PG 17 и PG 19

- **Контракты:** `K05` · **Эталон:** [wire-envelope-and-idempotency.json](../golden-vectors/wire-envelope-and-idempotency.json) · **Фазы:** `P04`, `P11`, `P14`

## Пошаговый сценарий
1. Выполнить `WireCommandStore::remember()` в `flexcms` (PG 17, fallback-ветка).
2. Повторить тот же ключ с тем же payload → получить `WireReplayRace` с `asReplay()`.
3. Выполнить аналогичный набор тестов во `flexcrm` (PG 19, нативный `DO SELECT ... RETURNING WITH (OLD AS prior)`).
4. Сравнить HTTP-коды, заголовки и RFC 9457 payload обеих систем.

## Отрицательные контроли
| Проверка | Вход | Ожидаемое наблюдение | Дефект |
|---|---|---|---|
| Тот же ключ, другой payload | Изменённый JCS | `409 idempotency_payload_mismatch` | Тихая подмена |
| Тот же ключ, другой actor/scope | Другой `scopeId` | `409 idempotency_scope_mismatch` | Cross-tenant replay |
| Дублирующийся JSON-ключ | `{"a":1,"a":2}` | `DuplicateJsonKeyException` | Неканоническая подпись |

## Пороги приёмки
- `100%` совпадение исходов PG 17 и PG 19 по всем 6 кейсам эталонного вектора.
