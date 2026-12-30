# DDL 04: Проекция `ModularBox` в единую БД PG 19 (точные схемы `cells.json`)

> **Важно (Opus #5 C1–C4, C6):** список схем генерируется строго из `flexcrm/architecture/manifests/cells.json`, `public.tenant_binding` **не изменяется** (никаких выдуманных колонок `isolation_mode`!), `ENABLE + FORCE` InitPlan RLS остаётся **всегда включённым**.

## 1. Реальные схемы tenant-клеток в одной БД `flexcrm_box` (PG 19)

| Клетка | Реальные схемы (`cells[*].owned_schemas`) | Роли |
|---|---|---|
| `crm` | `org`, `access`, `settings`, `entities`, `crm`, `sales`, `tasks`, `projects`, `boards`, `smart_process`, `sites`, `workflows`, `office_ops`, `calendar`, `attendance`, `commerce`, `mod`, `vert_construction`, `vert_hospitality`, `views`, `ext` | `crm_core_{owner,migrator,runtime}` |
| `files` | `files` | `office_files_{owner,migrator,runtime}` |
| `messenger` | `messenger`, `notifications` | `messenger_{owner,migrator,runtime}` |
| `feed` | `feed`, `audit`, `integration` | `feed_{owner,migrator,runtime}` |
| `ai` | `ai`, `ai_agt`, `ai_knk`, `ai_pxm` | `ai_gateway_{owner,migrator,runtime}` |
| `cms` *(только в `editions/box-crm-cms*`)* | `public` (с исключением `S21` в `version-exceptions.json` только для `box`!) | `cms_{owner,migrator,runtime}` |

> **`modules/central/*` НЕ монтируется в `ModularBox`:** это исключает конфликт `commerz-subscriptions` и двойного владельца схемы `integration` (в облаке `central` переименовывает свою копию в `cp_integration`, если понадобится). Вместо `modules/central/*` используется лёгкий адаптер **`BoxControlPlane`**.

## 2. `public.tenant_binding` и роли
- Существующая схема `public.tenant_binding` **не изменяется**.
- Установщик `ModularBox` генерирует **локальную Ed25519 пару ключей** и подписывает единственную строку `public.tenant_binding` (`tenant-postgres` и привилегия `CREATEDB` не требуются!).
- `LocalOperationExecutor` на каждом межмодульном хопе открывает транзакцию с `SET LOCAL ROLE <prefix>_runtime` и свежими `SET LOCAL` GUC (`S08`), сохраняя полное прохождение `42501` RLS-матрицы.
- Редакционные профили коробки: `editions/box-crm`, `editions/box-crm-cms`, `editions/box-crm-cms-store` (описаны в `architecture/manifests/profiles.json` и проверяются `tools/bin/gate --profile=box`).
