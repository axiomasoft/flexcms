# K10: `core/admin-kit`, `renderHook(HEAD_END)` ассеты с SRI и UI-безопасность

- **Версия:** 1.2 · **Владелец:** `flexcms/admin-kit` · **ADR:** [ADR-007](../../adr/ADR-007-two-layer-admin-kit-and-slot-extension-engine.md)
- **Фазы:** [P07](../../phases/P07.md) · **Маршруты:** [J03](../../journeys/J03-seo-module-admin-kit-end-to-end.md)

## 1. Инварианты UI-компонентов и безопасности
- `PackmanFilamentPlugin::enforce(true)` + `AzGuardPlugin::enforce(true)` (`ZeroArchAllowlistTest`).
- Никаких `@island` вокруг Livewire модалов и `FlexSlideOver` (`VisualEditorBladeGuardTest`).
- `FlexResource`: отделяет `slots.*`, оборачивает host + slot `Atomic` в одну DB-транзакцию (`databaseTransactions()`), возвращает `409 version_conflict` с источником (`host` / `slot:<id>`), шлёт `EntityDeleted` на удаление.
- `MediaPickerField` (переносится из **`packages/media/src/Filament/Components/MediaPickerField.php`** вместе с шаблоном `packages/media/resources/views/filament/media-picker-field.blade.php` → `core/admin-kit/resources/views/filament/media-picker-field.blade.php`, namespace `flex-admin-kit::`; в `packages/media` оставляется deprecated alias на 1 фазу) работает поверх `core/dam` (URL `/media/p/` + IDOR-проверка scope в `dehydrateStateUsing` и для кастомных `resolveAssetUsing`).
- **Встроенный `packages/seo`:** для `content.document` слот `SeoMetaTabSlot` пишет строго в `PageBody.seo` через операцию `content` (единый писатель — `packages/content`, `SiteBundle`/миграции не теряют SEO!); `seo_meta_revisions` — только для не-CMS сущностей; `seo_redirects_extra` удалена (используется `pub_redirects`); ключ `seo.robots_indexing` переносится из `packages/site` в `SeoSettingsDto`.
- `JsonSchemaSettingsForm`: сохраняет только изменённые overrides, «Сбросить» → `forget()`, секреты → `->password()->placeholder('••••')->dehydrated(fn ($s) => filled($s))` (0 секретов в Livewire snapshot!), `expectedVersion`.
- `ColorTokenField`: `ThemeColorSanitizer::sanitize()` + динамический `FilamentColor::register()` в middleware.

## 2. Публикация JS/CSS-ассетов (`WithAdminAssets`)
- Вывод тегов через **`PanelsRenderHook::HEAD_END`** с `Vite::cspNonce()` и **`integrity="sha384-..."`** (не `FilamentAsset::register()`!).
- Атомарный манифест (tmp + rename) в **`bootstrap/cache/flex-admin-assets.php`** (не в `public/`!).
- Проверка `@layer` для всего CSS, запрет `..`/symlinks/`.php`, grace-period GC старых хэш-директорий, выгрузка только для скомпилированных модулей.
