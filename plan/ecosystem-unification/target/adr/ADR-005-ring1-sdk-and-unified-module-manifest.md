# ADR-005: Ring-1 `flexcms/sdk` и контракт `ModuleContract`

- **Статус:** Принято (`D10` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K01](../specs/contracts/K01-five-entity-ontology-and-layer-boundaries.md), [K04](../specs/contracts/K04-location-transparent-operation-bus.md)
- **Связанные спецификации:** [specs/classes/01-sdk-and-module-manifest.md](../specs/classes/01-sdk-and-module-manifest.md)
- **Связанные фазы:** [P02](../phases/P02.md), [P11](../phases/P11.md)

## Контекст

Аудит Opus #2 нашёл две коллизии в первоначальном черновике `core/sdk`: (1) имя `ModuleManifest` сталкивалось с `Packman\Modules\Data\Manifest\ModuleManifest`; (2) `appSlot()` пересекалось со слотами UI (`PlacementSlot`), а метод `serviceProviderClass()` был случайно опущен. Также `flexcrm/packages/crm-sdk` нарушал правило `S17` («`packages/` содержит только нейтральное шасси»).

## Решение

1. Переименовать декларативный контракт в **`FlexCMS\Sdk\ModuleContract`** (0 `Illuminate\*`, 0 `Laravel\*`, 0 I/O).
2. Сохранить `serviceProviderClass(): ?string`, заменить `appSlot()` на **`homeApp(): ?string`** (топологическая подсказка; реальную привязку решает `TopologyCompiler`), включить `slotContributions()` и `adminAssets()`.
3. Разместить единый scalar-only **`OperationContext`** (с полем `deadline`) внутри `flexcms/sdk`.
4. Вынести CRM-специфичные контракты в **`flexcrm/modules/crm/Sdk`** (`flexcrm/crm-sdk`, сохраняет `CellModuleManifest::cellId()` и `VerticalComplianceSuite`).

## Последствия

- **Плюсы:** нет коллизий имён с Packman; полное соблюдение `S17` во `flexcrm`.
- **Цена:** обновление импортов `use FlexCrm\Sdk\...` в `P11`.
