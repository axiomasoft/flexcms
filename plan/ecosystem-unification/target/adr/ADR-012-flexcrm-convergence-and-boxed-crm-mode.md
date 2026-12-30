# ADR-012: Конвергенция `FlexCRM` и профиль `ModularBox` (`profiles.json`)

- **Статус:** Принято (`Q06`, `D16` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K12](../specs/contracts/K12-flexcrm-convergence-and-box-mode.md), [K04](../specs/contracts/K04-location-transparent-operation-bus.md)
- **Связанные спецификации:** [specs/ddl/04-flexcrm-box-single-db-projection.md](../specs/ddl/04-flexcrm-box-single-db-projection.md), [specs/classes/08-flexcrm-cutover-and-box.md](../specs/classes/08-flexcrm-cutover-and-box.md)
- **Связанные фазы:** [P10](../phases/P10.md), [P11](../phases/P11.md), [P12](../phases/P12.md), [P13](../phases/P13.md)

## Контекст

Аудит Opus #5 доказал, что нельзя: (1) добавлять `apps/box` как 7-ю клетку в `cells.json` (ломает `S15` single-owner); (2) включать `modules/central/*` в `apps/box` (конфликт `commerz-subscriptions` и двойной владелец `integration`); (3) выдумывать колонку `public.tenant_binding.isolation_mode` или отключать RLS (второй набор миграций и обход `S08`/`S11`); (4) импортировать `FlexCMS\*` из `modules/crm/Sites/*`; (5) держать `crm-sdk` в `packages/` (`S17`).

## Решение

1. **`P10`–`P11`:** синхронизировать 6 вендоров (включая `commerz`/`chatom` для облака!), подключить подписанный `type: "artifact"` `platform-dist`, перевести 6 клеток и 36 модулей на `flexcms/*`, обновить **6** `tools/deptrac/modules-<cell>.yaml`, перенести `crm-sdk` в **`modules/crm/Sdk`**.
2. **`P12`:** кормить `ShellBootstrapController` из **кросс-клеточного AOT-снапшота** (`modules.json`), оставить в `modules/crm/Sites/Application/Ports/` только `PublicSitePublisherPort` (адаптер — в отдельном пакете **`flexcrm/bridge-sites-flexcms`**, подключаемом только в `apps/box`).
3. **`P13` (`ModularBox`):**
   - Оформляется через **`architecture/manifests/profiles.json`** + **`tools/bin/gate --profile=box`** (не 7-я клетка `cells.json`!).
   - 1 БД PG 19 (`acc_<hex>` схема, реальные схемы из `cells.json`), `ENABLE + FORCE` InitPlan RLS **всегда включён**, локально сгенерированный Ed25519 ключ подписывает `public.tenant_binding` (`tenant-postgres` и `CREATEDB` не нужны!).
   - **`BoxControlPlane`** заменяет `modules/central/*` (локальные `entitlements.*`, `quotas.*`, `ai-metering.*`).
   - `LocalOperationExecutor` переключает `SET LOCAL ROLE <prefix>_runtime` и свежие GUC на каждом межмодульном хопе.
   - При подключении CMS-пакетов в коробку (`editions/box-crm-cms`, `box-crm-cms-store`) выделяется группа ролей `cms_owner/_migrator/_runtime` (`search_path=public`) и точечное исключение `S21` в `version-exceptions.json`.
   - `docker/box/compose.yaml` включает `realtime` и `scheduler`; **`pm.max_requests = 1` по умолчанию** (`N>1` только после `RequestStateLeakTest`; `Octane` запрещён).

## Последствия

- **Плюсы:** коробка использует те же RLS-миграции, роли и гейты, что и облако; 0 конфликтов схем/вендоров.
- **Цена:** отдельный профиль `profiles.json` + небольшой адаптер `BoxControlPlane`.
