# ADR-007: Двухуровневый AdminKit, `FormSlotHandler` и публикация ассетов с SRI

- **Статус:** Принято (`Q04`, `D06`, `D07` в [DECISION-REGISTER.md](../DECISION-REGISTER.md))
- **Связанные контракты:** [K09](../specs/contracts/K09-panels-contribution-and-slot-engine.md), [K10](../specs/contracts/K10-admin-kit-assets-and-ui-safety.md)
- **Связанные спецификации:** [ADMIN-KIT-SPEC.md](../ADMIN-KIT-SPEC.md), [examples/01-seo-module-with-admin-kit.md](../examples/01-seo-module-with-admin-kit.md)
- **Связанные фазы:** [P06](../phases/P06.md), [P07](../phases/P07.md), [P12](../phases/P12.md)

## Контекст

Аудит Opus #3 по реальным файлам `AdminPanelProvider.php`, `PanelContributionRegistry.php` и `packages/media/src/Filament/Components/MediaPickerField.php` выявил: отсутствие lifecycle сохранения слотов, риск обхода `pub_releases` SEO-вкладкой, ошибку вызова `getRouteName()` до регистрации роутов, перезапись нескольких `panelProviders()` одного модуля, игнорирование `$panel->getId()`, запекание feature-флагов в `route:cache`, и ограничения `FilamentAsset::register()` (нет SRI `integrity` и риск утечки `public/vendor/flex-admin/manifest.json`).

## Решение

1. **`core/panels` (surface-agnostic):**
   - Декларативный `ContributesToPanel::contribution()` (офлайн-компилируемый) с `NavTarget::page(Class)` (ленивый URL) и `FlexPage`/`FlexResource::shouldRegisterNavigation(): false`.
   - Эволюция существующего `SlotContribution` (`slot` + `priority` desc): добавляются `renderers: {filament, vue}`, JSON Schema, read/write Operation IDs, `version`.
   - Фикс `PanelContributionRegistry`: мерж нескольких провайдеров модуля, фильтрация по `$panel->getId()`, feature gating в `canAccess()`, единственный вызов `applyToPanel()` в `AdminPanelProvider`, мост для `AzGuardPlugin::navigationGroup()`.
2. **`FormSlotHandler`:** контракт сохранения слотов (`schema`, `hydrate`, `persist`, `consistency: Atomic|Outbox`); SEO-метаданные страниц (`packages/seo`) прикрепляются к черновику/ревизии/релизу (`pub_releases`).
3. **`core/admin-kit`:**
   - Публикация JS/CSS через `PanelsRenderHook::HEAD_END` с `Vite::cspNonce()` + SRI `integrity`, атомарный манифест **`bootstrap/cache/flex-admin-assets.php`** (не в `public/`!), проверка `@layer`, grace-period GC.
   - Перенос `MediaPickerField` из точного пути `packages/media/src/Filament/Components/MediaPickerField.php` поверх `core/dam` (с IDOR-проверкой scope в `dehydrateStateUsing`).
4. Облачный `FlexCRM` остаётся на Nuxt 4 SPA поверх `core/panels` (кросс-клеточный снапшот из `modules.json`). Filament допустим только для отдельной внутренней консоли `central` (`__Host-central_sid`).

## Последствия

- **Плюсы:** честный surface-agnostic контракт, атомарное сохранение вкладок без нарушения владения таблицами, нет дублей меню и утечек манифеста ассетов.
- **Цена:** единая правка `PanelContributionRegistry` и перенос `MediaPickerField` в `P06`–`P07`.
