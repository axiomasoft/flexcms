# ADR-009: Совместимость `PHP >=8.5 <8.7` и единый переносимый PG 17+ SQL (без ветвления!)

- **Статус:** Принято (`Q01`, `D09` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K05](../specs/contracts/K05-kernel-wire-and-pg17-19-compat.md)
- **Связанные спецификации:** [DISTRIBUTED-CHASSIS-MAP.md](../DISTRIBUTED-CHASSIS-MAP.md)
- **Связанные фазы:** [P02](../phases/P02.md), [P04](../phases/P04.md), [P11](../phases/P11.md)

## Контекст

Аудит Opus #2 проверил реальные файлы `TenantSqlTransaction.php`, `CellBootstrap.php` и `WireCommandStore.php`:
- Ни один из них не использует PHP 8.6-only синтаксис (`#[\NoDiscard]` нативен в PHP 8.5+).
- Ветвление `PgServerVersion` + кэш `WeakMap<PDO, int>` в `WireCommandStore` опасно за PgBouncer transaction pooling и rolling upgrade 17→19 — при этом **один** переносимый PG 17+ SQL работает отлично на PG 17, 18 и 19.

## Решение

1. Все пакеты `flexcms/core/*` объявляют **`"php": ">=8.5 <8.7"`**; PHPStan проверяет их с **`phpVersion: 80500`**, а CI `flexcrm` получает PHP 8.5 lint-проверку.
2. **Полный отказ от `PgServerVersion` и ветвления SQL:** `WireCommandStore::remember()` использует **один** переносимый PG 17+ путь:
   - проверка `transactionLevel() === 1` (+ `SHOW transaction_isolation = 'read committed'` в тестах);
   - `INSERT INTO <app>_wire_commands ... ON CONFLICT DO NOTHING RETURNING ...`;
   - при 0 строк: `SELECT ... FOR NO KEY UPDATE` + `replay()` (до 2 повторов вставки при конкурентном retention purge);
   - purge берёт тот же advisory lock `hashtextextended(key, 6051)`.
3. Перед `P04` выполняется grep-гейт по переносимым пакетам на `DO SELECT`, `WITH (OLD`, `uuidv7(`, virtual generated columns, `WITHOUT OVERLAPS`, `NOT ENFORCED`.
4. `FlexCRM` облако и `ModularBox` по-прежнему работают на PG 19 (`S07` трактуется как «PG ≥17 для шасси, PG 19 для продуктового деплоя FlexCRM»).

## Последствия

- **Плюсы:** нулевой риск `42601` за PgBouncer/rolling upgrade; вдвое проще тесты `J06`.
- **Цена:** 1 дополнительный SQL round-trip исключительно на редкой ветке replay.
