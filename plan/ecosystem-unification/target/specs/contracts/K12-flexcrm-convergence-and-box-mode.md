# K12: Конвергенция `FlexCRM` и профиль `ModularBox` (`profiles.json`)

- **Версия:** 1.2 · **Владелец:** `flexcrm` · **ADR:** [ADR-012](../../adr/ADR-012-flexcrm-convergence-and-boxed-crm-mode.md)
- **Фазы:** [P10](../../phases/P10.md), [P11](../../phases/P11.md), [P12](../../phases/P12.md), [P13](../../phases/P13.md) · **Маршруты:** [J09](../../journeys/J09-flexcrm-six-cell-cutover-and-gate.md), [J10](../../journeys/J10-flexcrm-box-composable-with-cms-and-store.md)

## 1. Облачный `FlexCRM` (`distributed`, 6 клеток)
- Потребляет `flexcms/*` через `type: "artifact"` `.private-platform/flexcms/dist` (`platform-lock.json` + `platform-trust.json`, в `.gitignore`). `sync-platform --from "$ECO_ARTIFACTS_DIR/P09/build/platform-dist" --profile=pipeline --verify` чистит целевой `dist/`, проверяет подпись и подмножество SHA вендоров против `private-packages.json`. Шаг интегрирован в `tools/bin/gate` (в `writeSet` `P10` добавлены `fetch-private`, `sync-cells`, `gate`).
- `flexcrm/packages/` полностью освобождён от дубликатов (вкл. удаление `packages/sdk`); CRM-SDK живёт в **`modules/crm/Sdk`** (`kind: library` в `modules.json`, PSR-4 **`FlexCrm\Sdk\`**).
- Правки Deptrac вносятся **в генератор `tools/bin/workspace`** (`deptrac-config`), затем пересобираются 6 `tools/deptrac/modules-<cell>.yaml` + обновляются `layers.yaml`/`deptrac.yaml`/`phpunit.xml` (`unit-packages` → `modules/crm/Sdk/tests/Unit`); `packages/testing` вычищен из `apps`, `modules`, `tools`, `.github/workflows`, `Makefile`, `phpunit.xml`. В `central` схема `integration` переименована в `cp_integration`.
- `ShellBootstrapController` питается из кросс-клеточного AOT-снапшота (`modules.json`); порт **`modules/crm/Sites/src/Application/Ports/PublicSitePublisherPort.php`** (PSR-4 `src/`); Deptrac правило `Sites\* ↛ FlexCMS\*` (новый адаптер `FlexCmsSiteAdapter` живёт в **`modules/box/BridgeSitesFlexCms`**, чтобы не ломать инвариант 36 модулей!).
- Все 12 шагов `tools/bin/gate --mode=full` (`FLEXCRM_PROFILE=full`) — `exit 0` (вкл. PG 19 `42501` RLS-матрицу).

## 2. Коробочный профиль `ModularBox` (`profiles.json`, `gate --mode=full --topology=box`)
- **Не** 7-я клетка в `cells.json` — регистрируется в `architecture/manifests/profiles.json` (`profiles.json ⊆ cells.json`). В `tools/bin/gate` добавляется флаг **`--topology=box`** (не конфликтует с `FLEXCRM_PROFILE` и сохраняет 12 `GATE_STEPS`).
- 1 БД PG 19 (точные схемы из `cells.json`, вкл. `meta` и без `ext`), `ENABLE + FORCE` InitPlan RLS **всегда включён**, единственный создатель `public.tenant_binding` — миграция `apps/crm` `000001*`, проверка подписи через `BoxControlPlane\TenantBindingVerifier` (`cd apps/box && ! composer why axiomasoft/tenant-postgres`, `CREATEDB` не нужен).
- **`BoxControlPlane`** заменяет `modules/central/*`.
- `LocalOperationExecutor` переключает **`SET LOCAL ROLE <prefix>_runtime`** строго первой командой в **Tx1** (`TenantSqlTransaction::run`), никогда в Tx0.
- `editions/{box-crm,box-crm-cms,box-crm-cms-store}`; для CMS-пакетов — роли `cms_{owner,migrator,runtime}` (`search_path=public`) и точечное исключение `S21` в `version-exceptions.json`.
- `docker/box/compose.yaml` собирается из `docker/app.Dockerfile` и `docker/php/fpm-pool.conf.tmpl` (процессы `realtime`/`scheduler` выводятся из `cells.json`); `pm.max_requests = 1` по умолчанию (`N>1` после `RequestStateLeakTest`; `Octane` запрещён).
