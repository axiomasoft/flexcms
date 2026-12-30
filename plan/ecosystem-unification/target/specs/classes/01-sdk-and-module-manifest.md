# Карта классов 01: `core/sdk` (`flexcms/sdk`, `ModuleContract`)

> См. [ADR-005](../../adr/ADR-005-ring1-sdk-and-unified-module-manifest.md), [K01](../contracts/K01-five-entity-ontology-and-layer-boundaries.md), [P02](../../phases/P02.md).

## 1. Ключевые контракты (`flexcms/core/sdk/src/`, 0 Laravel, 0 I/O)

| Класс / Интерфейс | Основные сигнатуры | Примечание |
|---|---|---|
| `FlexCMS\Sdk\ModuleContract` | `moduleSlug(): string`, `homeApp(): ?string`, `composerPackage(): string`, `ownedSchemas(): array`, `operationClasses(): array`, `eventConsumers(): array`, `serviceProviderClass(): ?string`, `entityTypeContributors(): array`, `permissionCatalogContributors(): array`, `settingsContributors(): array`, `placements(): array`, `slotContributions(): array`, `adminAssets(): array` | **Новый** интерфейс (нет коллизии с Packman; в исходном `flexcrm` существуют `FederatedModuleContract` и `ModuleManifest`); `appSlot()` → `homeApp()` |
| `FlexCMS\Sdk\Hierarchy\LtreePathCodec` | Pure-PHP кодировщик `ltree` | **Скопирован** в `core/sdk` (0 зависимости от `core/kernel` и `Illuminate\*`!) |
| `FlexCMS\Sdk\Operations\OperationContext` | Единый scalar-only DTO (включает `appId`, `scopePath`, `deadline`) | Единственный `OperationContext` в системе |
| `FlexCMS\Sdk\Settings\SettingsScopeHierarchy` | `levels(): array`, `defaultLevel(): string`, `canOverride(string $level, string $target): bool` | `CmsSettingsHierarchy` (`global→tenant→app→site`), `CrmSettingsHierarchy` (`global→plan_app→...→user`) |
| `FlexCMS\Sdk\Settings\SettingsDtoContract` | `schema(): array`, `fromArray(array $data): static`, `toArray(): array` | Флаги `x-flex-secret`, `x-flex-levels` |
| `FlexCMS\Sdk\Placements\AppPlacementDescriptor` | `placementId`, `appSlug`, `slot`, `surfaceMode`, `title`, `entrypoint`, `requiredAppSlot`, `requiredPermission`, `targetEntityTypes`, `sortOrder` | Единый для Filament и Nuxt |
| `FlexCMS\Sdk\Attributes\*` | `#[Operation]`, `#[ExposeRest]`, `#[ExposeWire]`, `#[ExposeMcp]`, `#[AllowInTransaction]`, `#[FromQuery]`, `#[FromRoute]`, `#[RequiresPermission]`, `#[RequiresEntitlement]` | `#[AllowInTransaction]` — только local-only |

## 2. Остаётся в `flexcrm/modules/crm/Sdk` (`kind: library`, PSR-4 **`FlexCrm\Sdk\`**, `S17`)
`VerticalModuleContract`, `VerticalEntityTypeContributor`, `VerticalLifecycleHook`, `PurgeBlocker`, `FederatedModuleContract`, `CellModuleManifest` (адаптер с `cellId()`), `FinanceDocument*`, `VatRateCode`, `DiscussionProfile`, `DriveProfile`, `VerticalComplianceSuite`.
