# CA-29. Удалить партиционированную инфраструктуру из `core/outbox`

**Приоритет:** P1. **Зависимости:** `CA-28`. **Владелец:** `core/outbox`.

## Объём

1. Сначала развязать зависимости `ClassicOutboxDriver`/`ClassicOutboxSchema`:
   - `Consumer\EqualJitterBackoff` → `Kernel\Retry\EqualJitterBackoff`
   - Валидация/экранирование идентификаторов из `OutboxSchemaConfig` → локально
   - `DirtySet\RuntimePoisonedException` → `core/runtime` (из `CA-28`)
2. Удалить `Intent/`, `DirtySet/`, `Transport/`, `Routing/`, партиционированные `Consumer/` и `Schema/`, `OutboxWriter`, `PartitionedPgOutboxDriver`, remote custody и integration schema installer.
3. Полностью сохранить `core/outbox/src/Classic/`.

## Приёмка

- `ClassicOutboxPg17Test`, `AssembledOutboxDeliveryTest`, `tests/Arch`.
- Проверить отсутствие данных в партиционированных таблицах на всех развёртываниях перед удалением DDL.
