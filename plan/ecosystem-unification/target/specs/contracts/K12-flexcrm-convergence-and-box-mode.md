# K12: Конвергенция `FlexCRM` и профиль `ModularBox` (`profiles.json`)

- **Версия:** 1.1 · **Владелец:** `flexcrm` · **ADR:** [ADR-012](../../adr/ADR-012-flexcrm-convergence-and-boxed-crm-mode.md)
- **Фазы:** [P10](../../phases/P10.md), [P11](../../phases/P11.md), [P12](../../phases/P12.md), [P13](../../phases/P13.md) · **Маршруты:** [J09](../../journeys/J09-flexcrm-six-cell-cutover-and-gate.md), [J10](../../journeys/J10-flexcrm-box-composable-with-cms-and-store.md)

## 1. Облачный `FlexCRM` (`distributed`, 6 клеток)
- Потребляет `flexcms/*` через `type: "artifact"` `.private-platform/flexcms/dist` (`platform-lock.json` + `platform-trust.json`). `sync-platform --verify` проверяет подмножество SHA вендоров против `private-packages.json`.
- `flexcrm/packages/` полностью освобождён от дубликатов; CRM-SDK живёт в **`modules/crm/Sdk`** (`flexcrm/crm-sdk`, `S17`).
- Обновлены все 6 `tools/deptrac/modules-<cell>.yaml`; `grep -rn 'packages/testing' apps tools ; test $? -eq 1`.
- `ShellBootstrapController` питается из кросс-клеточного AOT-снапшота (`modules.json`); Deptrac правило `Sites\* ↛ FlexCMS\*` (адаптер в `flexcrm/bridge-sites-flexcms`).
- Все 12 шагов `tools/bin/gate` — `exit 0` (вкл. PG 19 `42501` RLS-матрицу).

## 2. Коробочный профиль `ModularBox` (`profiles.json`, `gate --profile=box`)
- **Не** 7-я клетка в `cells.json` — регистрируется в `architecture/manifests/profiles.json`.
- 1 БД PG 19 (реальные схемы из `cells.json`), `ENABLE + FORCE` InitPlan RLS **всегда включён**, самоподписанный Ed25519 `public.tenant_binding` (`composer why axiomasoft/tenant-postgres` должен падать, `CREATEDB` не нужен).
- **`BoxControlPlane`** заменяет `modules/central/*`.
- `LocalOperationExecutor` переключает `SET LOCAL ROLE <prefix>_runtime` на каждом хопе.
- `editions/{box-crm,box-crm-cms,box-crm-cms-store}`; для CMS-пакетов — роли `cms_{owner,migrator,runtime}` (`search_path=public`) и точечное исключение `S21` в `version-exceptions.json`.
- `docker/box/compose.yaml` включает `realtime` и `scheduler`; `pm.max_requests = 1` по умолчанию (`N>1` после `RequestStateLeakTest`; `Octane` запрещён).
