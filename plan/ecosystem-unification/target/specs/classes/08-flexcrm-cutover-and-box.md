# Карта классов 08: Конвергенция `FlexCRM` и профиль `ModularBox` (v3.2)

> См. [ADR-012](../../adr/ADR-012-flexcrm-convergence-and-boxed-crm-mode.md), [K12](../contracts/K12-flexcrm-convergence-and-box-mode.md), [P10](../../phases/P10.md)–[P13](../../phases/P13.md).

## 1. Замена классов в 6 клетках и 36 модулях `flexcrm` (`P11`)

| Было | Стало |
|---|---|
| `FlexChassis\{Kernel,Wire,Outbox,Runtime,Testing}\*` | `FlexCMS\{Kernel,Wire,Outbox,Runtime,Testing}\*` |
| `FlexChassis\Runtime\Http\CellBootstrap` | `FlexCMS\Runtime\Bootstrap\AppBootstrap` (`RuntimeTopology::Distributed`) |
| `FlexCrm\Sdk\{ModuleManifest,Attributes\*,Access\*,Settings\*,Placements\*,Entity\{EntityRef,EntityTypeContributor,EntitySummaryItem},Operations\*}` | `FlexCMS\Sdk\*` (`ModuleContract`!) |
| `FlexCrm\Sdk\{Vertical*,Federated*,FinanceDocument*,VatRateCode,DiscussionProfile,DriveProfile}` + `CellModuleManifest` + `VerticalComplianceSuite` | **`modules/crm/Sdk`** (`kind: library` в `modules.json`, PSR-4 **`FlexCrm\Sdk\`**, соблюдает `S17`!) |

*(Удаляются все 6 `packages/{kernel,wire,outbox,runtime,testing,sdk}`. Правки Deptrac вносятся **в генератор `tools/bin/workspace`** (`deptrac-config`), затем пересобираются 6 `tools/deptrac/modules-<cell>.yaml` + `layers.yaml` + `deptrac.yaml` + `phpunit.xml` (`unit-packages` → `modules/crm/Sdk/tests/Unit`). `packages/testing` вычищается из `.github/workflows/ci.yml`, `Makefile` и `modules/**/phpunit*.xml`. В `central` схема `integration` переименовывается в **`cp_integration`**.)*

## 2. Швы `Settings`, `ShellBootstrap` и `Sites` (`P12`)
- `modules/crm/Settings/Infrastructure/SettingsModuleManifest.php` → `CrmSettingsHierarchy` (`global`!) + `SettingsSchemaRegistry`.
- `modules/crm/Organization/.../ShellBootstrapController.php` → **кросс-клеточный AOT-снапшот**, скомпилированный из `modules.json` (видит вклады `messenger`, `files`, `ai`!).
- **`modules/crm/Sites/src/Application/Ports/PublicSitePublisherPort.php`** (внутри PSR-4 `src/`!) — единственный контракт; новый адаптер `FlexCmsSiteAdapter` размещается в **`modules/box/BridgeSitesFlexCms`** (`P13`, не ломает инвариант 36 модулей и не тянет `flexcms/site` в облачный `apps/crm`! Deptrac `Sites\* ↛ FlexCMS\*`).

## 3. Профиль `ModularBox` (`P13`)
- `architecture/manifests/profiles.json` (`profiles.json ⊆ cells.json`) + **`tools/bin/gate --mode=full --topology=box`** (сохраняет `FLEXCRM_PROFILE` и 12 `GATE_STEPS`; добавляет `workspace analysis-paths --profile=box` и `deptrac-config --profile=box`).
- `modules/box/ControlPlane/` (`BoxControlPlane` + `TenantBindingVerifier` для `public.tenant_binding` из миграции `apps/crm` `000001*`, без `modules/central/*`!).
- `editions/{box-crm,box-crm-cms,box-crm-cms-store}/`, `docker/box/compose.yaml` (на основе `docker/app.Dockerfile` и `docker/php/fpm-pool.conf.tmpl`; процессы `realtime`/`scheduler` выводятся из `cells.json`; `pm.max_requests = 1`).
- `composer.json`/`composer.lock` добавляют path-репозиторий `modules/box/*`; `phpunit.xml` добавляет testsuite `box`.
