# K05: `Kernel`, `Wire`, единый PG 17+ SQL и `strictBackendAffinity`

- **Версия:** 1.2 · **Владелец:** `flexcms/kernel`, `flexcms/wire` · **ADR:** [ADR-004](../../adr/ADR-004-distributed-chassis-absorption-kernel-wire-outbox-runtime.md), [ADR-009](../../adr/ADR-009-php85-86-and-pg17-19-dual-compatibility-contract.md)
- **Фазы:** [P02](../../phases/P02.md), [P04](../../phases/P04.md), [P11](../../phases/P11.md) · **Маршруты:** [J06](../../journeys/J06-wire-pg17-pg19-idempotency-parity.md)

## 1. Единый PG 17+ путь в `WireCommandStore` (без `PgServerVersion`!)
- Шаблон таблицы: `<app>_wire_commands` (соответствует `[a-z][a-z0-9_]{0,48}_wire_commands`), `json`, `incarnation varchar(128)`, **`input_hash varchar(96) ~ '^jcs-sha256-v1:[0-9a-f]{64}$'`**, InitPlan RLS (`{{account_guc}}`), `expires_at` (задаётся в `INSERT` как `clock_timestamp() + make_interval(secs => ?)` из `$retentionSeconds`) + индекс, `CHECK (response_status BETWEEN 100 AND 599)`.
- Сохраняется живой публичный API (`tryLock`/`observeReplay`/`remember`/`lockKey`/`usesSharedControlDatabase`/`schemaSql` + `WireReplayRace`) и добавляется `purge(int $limit): int`.
- Один SQL-алгоритм для PG 17, 18 и 19:
  1. Проверка `transactionLevel() === 1` (+ `SHOW transaction_isolation = 'read committed'` в тестах).
  2. `INSERT ... ON CONFLICT DO NOTHING RETURNING ...`.
  3. При 0 строк: `SELECT ... FOR NO KEY UPDATE` + `replay()` (до 2 повторов при конкурентном purge).
  4. Retention purge берёт advisory lock `hashtextextended(key, 6051)`.
- Подпись HMAC-SHA256 над RFC 8785 JCS; дубли JSON-ключей отклоняются (`DuplicateJsonKeyException`).

## 2. Совместимость с PgBouncer и PHP 8.5/8.6
- `TenantSqlTransaction` получает флаг **`strictBackendAffinity`** (`true` только в `distributed` без transaction pooler; `false` в `classic`/PgBouncer).
- `composer.json` всех `core/*`: `"php": ">=8.5 <8.7"`; PHPStan `phpVersion: 80500`.
- В `P04` выполняется acceptance grep-гейт `! git grep -n 'uuidv7(' -- core/wire core/outbox core/kernel` (PG 18 `uuidv7()` запрещён на PG 17 — используется app-generated `UuidV7` и `gen_random_uuid()` для `lease_token`).
