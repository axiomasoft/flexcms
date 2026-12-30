# DDL-спецификации PostgreSQL 17 / 19 (v3)

Общие правила для всех новых миграций в `flexcms` и `flexcrm`:
1. Идентификаторы: `uuid` (`UUIDv7` из `FlexCMS\Kernel\Identifiers\UuidV7`).
2. Строковые ключи/слаги: `COLLATE "C"`.
3. Временные метки: `timestamptz(6)` с `DEFAULT clock_timestamp()`.
4. Строгие проверки: `CHECK ((...) IS TRUE)` (защита от `NULL`-обхода).
5. Запрещены `float4`/`float8`/`real`/`double precision`/`citext` и межмодульные/межсхемные FK.
6. Никакого `loadMigrationsFrom()` и DDL в веб-запросах — строго `SchemaGroupExecutor` (или `meta.schema_migrations` во `flexcrm`).

## Индекс файлов DDL
- [01-apps-identity-and-settings-cascade.md](01-apps-identity-and-settings-cascade.md) — `app_apps`, `app_module_bindings`, `core/identity`, расширение `sys_settings`
- [02-wire-commands-and-dual-outbox.md](02-wire-commands-and-dual-outbox.md) — `wire_commands` (PG 17/19), `sys_outbox_events` (`classic`), `integration.{events,deliveries,intents}` (`partitioned-pg`)
- [03-extensions-scope-generalization.md](03-extensions-scope-generalization.md) — `ext_scope_grants` и переименование `mig_*` → `bnd_*`
- [04-flexcrm-box-single-db-projection.md](04-flexcrm-box-single-db-projection.md) — проекция `FlexCRM Box` в единую БД без `tenant-postgres`
