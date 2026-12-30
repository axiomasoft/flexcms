# DDL 04: Проекция `ModularBox` в единую БД PG 19 (точные схемы `cells.json`, v3.2)

> **Важно:** список схем **генерируется** из `flexcrm/architecture/manifests/cells.json` (`cells[*].owned_schemas`) с проверкой `profiles.json ⊆ cells.json`. `public.tenant_binding` **не изменяется**, `ENABLE + FORCE` InitPlan RLS остаётся **всегда включённым**.

## 1. Реальные схемы tenant-клеток в одной БД `flexcrm_box` (PG 19)

| Клетка | Реальные схемы (`cells[*].owned_schemas`) | Роли |
|---|---|---|
| `crm` | `org`, `access`, `settings`, `entities`, `crm`, `sales`, `tasks`, `projects`, `boards`, `smart_process`, `sites`, `workflows`, `office_ops`, `calendar`, `attendance`, `commerce`, `mod`, `vert_construction`, `vert_hospitality`, `views`, **`meta`** *(без `ext` — `ext` только cross-cell!)* | `crm_core_{owner,migrator,runtime}` |
| `files` | `files` | `office_files_{owner,migrator,runtime}` |
| `messenger` | `messenger`, `notifications` | `messenger_{owner,migrator,runtime}` |
| `feed` | `feed`, `audit`, `integration` | `feed_{owner,migrator,runtime}` |
| `ai` | `ai`, `ai_agt`, `ai_knk`, `ai_pxm` | `ai_gateway_{owner,migrator,runtime}` |
| `cms` *(только в `editions/box-crm-cms*`)* | `public` (с исключением `S21` в `version-exceptions.json` только для `box`!) | `cms_{owner,migrator,runtime}` |

> **`modules/central/*` НЕ монтируется в `ModularBox`:** вместо него работает `BoxControlPlane`. В облачном контуре (`P11`) схема `integration` в `central` конкретно переименовывается в **`cp_integration`**, устраняя двойного владельца в `data-ownership.json`.

## 2. `public.tenant_binding`, верификатор и роли
- Единственный создатель `public.tenant_binding` в `ModularBox` — миграция `apps/crm/database/migrations/2026_01_01_000001*` (дубль в `000002*` пропускается в профиле `box`).
- Установщик `ModularBox` генерирует **локальную Ed25519 пару ключей** (`storage/app/box/binding.{key,pub}`), подписывает единственную строку `public.tenant_binding`, а `BoxControlPlane\TenantBindingVerifier` проверяет подпись публичным ключом при старте (`tenant-postgres` и `CREATEDB` не требуются).
- `LocalOperationExecutor` переключает роль **`SET LOCAL ROLE <prefix>_runtime`** **строго первой командой внутри `TenantSqlTransaction::run` (Tx1)** — никогда в Tx0! — сохраняя полное прохождение `42501` RLS-матрицы.
- Редакционные профили коробки: `editions/box-crm`, `editions/box-crm-cms`, `editions/box-crm-cms-store` (описаны в `architecture/manifests/profiles.json` и проверяются `tools/bin/gate --mode=full --topology=box`).
