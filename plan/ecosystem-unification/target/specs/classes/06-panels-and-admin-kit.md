# Карта классов 06: `core/panels` (`FormSlotHandler`), `core/admin-kit` и `packages/seo`

> См. [ADR-007](../../adr/ADR-007-two-layer-admin-kit-and-slot-extension-engine.md), [ADMIN-KIT-SPEC.md](../../ADMIN-KIT-SPEC.md), [K09](../contracts/K09-panels-contribution-and-slot-engine.md), [K10](../contracts/K10-admin-kit-assets-and-ui-safety.md), [P06](../../phases/P06.md), [P07](../../phases/P07.md).

## 1. Слой 1: `core/panels` (`FlexCMS\Panels\`, surface-agnostic)

| Класс | Назначение и исправления |
|---|---|
| `Registries\NavigationRegistry` | Декларативный `ContributesToPanel::contribution()`, ленивый **`NavTarget::page(Class)`**, топосортировка `after:`, стабильный ID группы, мост для `AzGuardPlugin::navigationGroup()`. |
| `Data\SlotContribution` *(эволюция существующего!)* | Сохраняет `slot` + `priority` desc; добавляет `renderers: ['filament' => Class, 'vue' => string]`, JSON Schema, read/write Operation IDs, `version`. |
| `Contracts\FormSlotHandler` | `schema(SlotContext)`, `hydrate(SlotContext): SlotState`, `persist(SlotContext, array $dirty, int $expectedVersion)`, `consistency(): SlotConsistency` (`Atomic\|Outbox`). |
| `Registries\SettingsSchemaRegistry` | Типобезопасный `ScopePath`, единый источник правды для `x-flex-secret` / `x-flex-levels` / `public_safe`. |
| `Registries\SearchProviderRegistry` | Раздельные `scopeColumn(): string` и `scopeId(ExecutionContext): string`. |
| `Registries\AppPlacementRegistry` | Читает кросс-клеточный AOT-снапшот из `modules.json` для `ui-bootstrap/v1`. |
| `Registry\PanelContributionRegistry` | Мерж нескольких `panelProviders()` на модуль, фильтр по `$panel->getId()`, feature gating в `canAccess()`, единственный вызов `applyToPanel()` в `AdminPanelProvider`. |

## 2. Слой 2: `core/admin-kit` (`FlexCMS\AdminKit\`) и встроенный `packages/seo`
- **`Assets\AdminAssetRegistry` + `PublishAdminAssetsCommand`:** вывод через **`PanelsRenderHook::HEAD_END`** с `Vite::cspNonce()` и SRI `integrity`, атомарный манифест **`bootstrap/cache/flex-admin-assets.php`**, проверка `@layer`, grace-period GC.
- **`Components\MediaPickerField`:** переносится из реального пути **`packages/media/src/Filament/Components/MediaPickerField.php`** поверх `core/dam` (URL `/media/p/` + IDOR-проверка scope в `dehydrateStateUsing`).
- **`Foundation\{FlexResource,FlexPage,FlexCluster,FlexSlideOver,FlexWidget}`:** `shouldRegisterNavigation(): false` по умолчанию; `databaseTransactions()` + разделение `slots.*` + `409 version_conflict` (`host`/`slot:<id>`) + `EntityDeleted`.
- **`Components\JsonSchemaSettingsForm`:** только overridden поля, `forget()`, `->password()->placeholder('••••')->dehydrated(fn ($s) => filled($s))`, `expectedVersion`.
- **`packages/seo` (`FlexCMS\Seo\`):** встроенный изолированный пакет (`seo_meta_revisions`, `SeoMetaTabSlot implements FormSlotHandler`, `SeoSettingsDto`, `SeoOverviewPage`).
