# Карта классов 08: Конвергенция `FlexCRM` и профиль `ModularBox`

> См. [ADR-012](../../adr/ADR-012-flexcrm-convergence-and-boxed-crm-mode.md), [K12](../contracts/K12-flexcrm-convergence-and-box-mode.md), [P10](../../phases/P10.md)–[P13](../../phases/P13.md).

## 1. Замена классов в 6 клетках и 36 модулях `flexcrm` (`P11`)

| Было | Стало |
|---|---|
| `FlexChassis\{Kernel,Wire,Outbox,Runtime,Testing}\*` | `FlexCMS\{Kernel,Wire,Outbox,Runtime,Testing}\*` |
| `FlexChassis\Runtime\Http\CellBootstrap` | `FlexCMS\Runtime\Bootstrap\AppBootstrap` (`RuntimeTopology::Distributed`) |
| `FlexCrm\Sdk\{ModuleManifest,Attributes\*,Access\*,Settings\*,Placements\*,Entity\{EntityRef,EntityTypeContributor,EntitySummaryItem},Operations\*}` | `FlexCMS\Sdk\*` (`ModuleContract`!) |
| `FlexCrm\Sdk\{Vertical*,Federated*,FinanceDocument*,VatRateCode,DiscussionProfile,DriveProfile}` + `CellModuleManifest` + `VerticalComplianceSuite` | **`modules/crm/Sdk`** (`flexcrm/crm-sdk`, соблюдает `S17`!) |

*(Обновляются все **6** конфигов `tools/deptrac/modules-<cell>.yaml` и скрипты `apps/central`, ссылавшиеся на `packages/testing/tests/integration-bootstrap.php`.)*

## 2. Швы `Settings`, `ShellBootstrap` и `Sites` (`P12`)
- `modules/crm/Settings/Infrastructure/SettingsModuleManifest.php` → `CrmSettingsHierarchy` (`global`!) + `SettingsSchemaRegistry`.
- `modules/crm/Organization/.../ShellBootstrapController.php` → **кросс-клеточный AOT-снапшот**, скомпилированный из `modules.json` (видит вклады `messenger`, `files`, `ai`!).
- `modules/crm/Sites/Application/Ports/PublicSitePublisherPort.php` — единственный контракт; `FlexCmsSiteAdapter` вынесен в отдельный пакет **`flexcrm/bridge-sites-flexcms`** (подключается только в `apps/box`, Deptrac `Sites\* ↛ FlexCMS\*`).

## 3. Профиль `ModularBox` (`P13`)
- `architecture/manifests/profiles.json` + схема + **`tools/bin/gate --profile=box`** (не 7-я клетка в `cells.json`!).
- `modules/box/ControlPlane/` (`BoxControlPlane`: лицензия, квоты, локальный AI metering — без `modules/central/*`!).
- `editions/{box-crm,box-crm-cms,box-crm-cms-store}/`, `docker/box/compose.yaml` (PG 19, `realtime` + `scheduler`, `pm.max_requests = 1`).
