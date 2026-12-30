# K09: Surface-agnostic `core/panels` и контракт `FormSlotHandler`

- **Версия:** 1.1 · **Владелец:** `flexcms/panels` · **ADR:** [ADR-006](../../adr/ADR-006-typed-app-and-module-settings-cascade-dto.md), [ADR-007](../../adr/ADR-007-two-layer-admin-kit-and-slot-extension-engine.md)
- **Фазы:** [P06](../../phases/P06.md), [P12](../../phases/P12.md) · **Маршруты:** [J02](../../journeys/J02-app-and-site-scope-isolation.md), [J03](../../journeys/J03-seo-module-admin-kit-end-to-end.md), [J09](../../journeys/J09-flexcrm-six-cell-cutover-and-gate.md)

## 1. Ключевые контракты
- **Декларативность:** `ContributesToPanel::contribution()` (офлайн-компилируемый), **`NavTarget::page(Class)`** (ленивый URL; запрещён `getRouteName()` на регистрации!).
- **Навигация:** `FlexPage`/`FlexResource::shouldRegisterNavigation(): false`; топосортировка `after:`; стабильные непереводимые ID групп и ключи перевода для label; мост совместимости для `AzGuardPlugin::navigationGroup()`.
- **Эволюция `SlotContribution`:** сохраняет существующие `slot` + `priority` desc, добавляет `renderers: {filament, vue}`, JSON Schema, read/write Operation IDs, `version` и контракт **`FormSlotHandler`** (`schema`, `hydrate`, `persist`, `consistency: Atomic|Outbox`).
- **Исправления `PanelContributionRegistry`:** мерж нескольких `panelProviders()` на модуль, фильтрация `applyToPanel()` по `$panel->getId()`, проверка feature-флагов в `canAccess()`, единственный вызов `applyToPanel()` в `AdminPanelProvider`.
- **Типобезопасные скоупы:** `ScopePath` в `SettingsSchemaRegistry`; раздельные `scopeColumn(): string` и `scopeId(ExecutionContext): string` в `SearchProviderRegistry`.
- **Кросс-клеточный `AppPlacementRegistry`:** питается из AOT-снапшота `modules.json` для `ui-bootstrap/v1`.
