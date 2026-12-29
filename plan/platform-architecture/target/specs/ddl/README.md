# Стандарты DDL PostgreSQL 17 (`specs/ddl/` v2)

> Clean-slate целевая схема PG 17 (решение A2). Все миграции наследуют `Packman\Schema\Laravel\PackmanMigration` (`hasTables(): false`). Автозагрузка `packman.schema.auto_load_migrations = false`; `loadMigrationsFrom()` запрещён (`NoAutoMigrationsArchTest`).

## 1. Обязательные соглашения PG 17

| Правило | Требование |
|---|---|
| Идентификаторы | `UUIDv7` (`uuid`) для доменных сущностей; короткие строковые ключи (`node_id`, `handle`, `host`, `normalized_path`) строго с `COLLATE "C"` |
| Время | `timestamptz(6)` в UTC; для окон истечения, аренды и `T2` использовать `clock_timestamp()` **после** ожидания блокировки |
| Строковые дайджесты | `char(64)` с `CHECK (col ~ '^[0-9a-f]{64}$')` для SHA-256 и `restore_epoch` |
| Проверка JSONB | `CHECK ((jsonb_typeof(col) = 'object' AND ...) IS TRUE)` — всегда оборачивать в `IS TRUE` (иначе `NULL` проходит `CHECK`!) |
| Составные ключи сайта | `S = (installation_id uuid, site_id uuid)` в каждом запросе и каждом внутрисайтовом FK (`ON DELETE RESTRICT`) |
| Нормализация URL | `octet_length(normalized_path) BETWEEN 1 AND 1536 AND normalized_path IS NFC NORMALIZED` (предел B-tree индекса) |
| Индексация JSONB | `USING gin (col jsonb_path_ops)` для фильтрации `@>` |
| Поиск | `tsvector` (`search_tsv`) + `GIN` + `pg_trgm` (`gin_trgm_ops`) |
| Имена ограничений | Через `ConstraintNames` (при длине > 63 байт: 54 байта + `_` + 8 hex SHA-1; проверять коллизии до DDL) |
| Expand-only эволюция | Запрещены `DROP COLUMN`, `RENAME COLUMN`, неконкурентные тяжёлые индексы без `lock_timeout` (проверяет `CoreX\Schema\MigrationStaticAnalyzer`) |

## 2. Индексы спецификаций DDL

| Файл | Покрытие |
|---|---|
| [01-core-access-tenant-control.md](01-core-access-tenant-control.md) | `control` DB (`corex_scope_*`), `azg_*`, `tenant_pg_*`, все 17 `core/*` (`sys_settings`, `sys_lifecycle_locks`, `sys_api_idempotency`, `sys_attribute_*`, `corex_search_*`, `ntf_*`, `sys_api_webhook_*`, `corex_transfer_*`, `sys_wakeup_requests`, `sys_workflow_*`, `root_*`/`wsp_*`/`tnt_*`) |
| [02-site-trust-setup-system.md](02-site-trust-setup-system.md) | `site_sites`, `site_bindings`, `site_groups`, `users`, `customers`, `trs_*`, `stp_steps`, `sys_installations`, `sys_restrictions` |
| [03-media-dam.md](03-media-dam.md) | `v_blobs`, `med_files`, `med_folders`, `med_tags`, `med_file_tags`, `med_relations`, `med_operations`, `med_conversions`, `med_tombstones`, `cms_med_placements`, `cms_med_presets` |
| [04-content-blueprints-publication.md](04-content-blueprints-publication.md) | `cms_documents`, `cms_document_variants`, `cms_drafts`, `cms_revisions`, `cms_references`, `cms_blueprints`, `ct_{handle}`, `pub_releases`, `pub_release_heads`, `pub_routes`, `pub_redirects`, `pub_preview_tokens` |
| [05-store-extensions-forms-chat.md](05-store-extensions-forms-chat.md) | `str_*`, `cmz_checkout_offers` (+ [UR-04](../upstream-requests/UR-04-commerz.md)), `ext_*`, `frm_*`, `cht_site_spaces`, `mig_*` |

## 3. 4-сторонняя проверка эквивалентности каталога (`CoreX\Schema`)

Перед допуском любого релиза `CompareSchema` сравнивает нормализованные каталоги PG 17 (без волатильных OID/timestamps/batch) в 4 режимах:
1. Чистая установка схемы `N`.
2. Обновление `N-1 → N` (начиная со следующего релиза после базового clean-slate `v2.0`).
3. Повторный запуск `apply` на `N` (ожидается 0 изменений).
4. Гонка двух параллельных CLI-процессов `apply` (один выполняет DDL, второй безопасно ждёт advisory-блокировку и видит 0 оставшихся шагов).

## 4. Единый порядок блокировок

Подробный 5-уровневый протокол: [../ownership.md](../ownership.md#4-глобальный-5-уровневый-порядок-блокировок-pg-17-read-committed).
