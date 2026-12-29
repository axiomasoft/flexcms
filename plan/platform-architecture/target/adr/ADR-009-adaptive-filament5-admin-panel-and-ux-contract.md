# ADR-009: Единая адаптивная админка Filament 5 и UX-контракт `/admin`

- **Статус:** Принято (v2)
- **Связанные контракты:** [K08](../specs/contracts/K08-admin-filament5-ux-and-safety.md), [K04](../specs/contracts/K04-identity-azguard-and-host-security.md)
- **Связанные спецификации:** [ADMIN-UX-MAP.md](../ADMIN-UX-MAP.md), [06-admin-filament-azguard.md](../specs/classes/06-admin-filament-azguard.md)
- **Связанные маршруты:** [J03](../journeys/J03-shared-sections-visual-editor-and-octane.md), [J06](../journeys/J06-azguard-admin-rbac-and-isolation.md)
- **Связанные фазы:** [P09](../phases/P09.md)

## Контекст

Аудит `AdminPanelProvider.php` и 15 существующих экранов показал три критические проблемы:
1. Все 15 Filament-страниц и виджетов используют трейты `Packman\Filament\Concerns\Authorization\Authorizes*` вместо `AzGuard\Filament\Concerns\Authorizes*`, что роняет `AzGuardPlugin::boot()` при `enforce(true)`.
2. Отсутствует router alias `'packman.panel'`, из-за чего `Packman\Filament\Internal\Http\DispatchPanelMiddleware` на живом HTTP-запросе отдаёт `abort(403)`.
3. Существуют параллельные legacy Blade-контроллеры (`app/Bridge/Admin/` — 8 ф., `app/Bridge/Boot/` — 6 ф., `app/Publication/PublicationPanel.php` + 2 Blade), ручной `AdminPanelPluginRegistry`, `CmsFilamentSurfaceGate`, `EditorsPage.php` и 7 разнородных `*FilamentPlugin`.

## Решение

1. **Единственная адаптивная панель `/admin` (Filament 5 + Livewire 4 + `@themeply/css` Tailwind v4 OKLCH):**
   - `PackmanFilamentPlugin::make()->guardPanel('admin')->enforce(true)` **И** `AzGuardPlugin::make()->guardPanel('admin')->enforce(true)` работают **совместно**: `AzGuardFilamentSecurityRegistrar` автоматически обнаруживает `PackmanFilamentServiceProvider` и не дублирует хуки, а `CompositeFilamentPanelPlugin` + `AzGuardFilamentSurfaceGate` выступают единым арбитром.
   - В `bootstrap/app.php` / `PanelsServiceProvider` обязательно регистрируется router alias **`'packman.panel'`** (связанный с контекстным middleware сайта).
   - **Все ресурсы, страницы, виджеты и relation managers обязаны использовать `AzGuard\Filament\Concerns\Authorizes{Resource,Page,Widget,RelationManager}`** (они внутри `use` соответствующие трейты `Packman`, поэтому удовлетворяют оба плагина одновременно). Контролируется AST-тестом `AzGuardSurfaceTraitArchTest`.
   - `->strictAuthorization()` включён на панели.

2. **Контракт вкладов `core/panels` (`CoreX\Panels\`):**
   - Модули регистрируют UI через `WithPanels` → `PanelContribution`, `SettingsContribution`, `SlotContribution`, `SavedViewPreset`.
   - 5 канонических групп навигации (`AdminNavGroup`): «Контент», «Магазин» (только при Store), «Коммуникации» (только при Forms/Chat), «Команда и доступ» (`AzGuard`), «Настройки и система» (`SettingsCluster` из 6 категорий с поиском + `DeveloperCluster`).
   - **Прогрессивное раскрытие:** на односайтовом сайте без `forms`/`store`/`chat` владелец видит ровно **7 пунктов меню**, а `Site Switcher` и `Locale Switcher` полностью скрыты.

3. **5 обязательных защит UI/Livewire 4:**
   - **Запрет `@island` вокруг инспектора блоков и модалок** (гонка last-response-wins) → дочерний компонент `<livewire:flexcms-block-inspector :key="..." />` + `Schema::lazyLoaded()`.
   - **`lock_version` в `EditRecord::beforeSave()`** с `$this->halt(true)` до `handleRecordUpdate()`, без потери введённых данных.
   - **`MediaPicker` через `Action::slideOver()`** (никаких конфликтующих вложенных модалок после `filament:optimize`) + проверка `AzGuard` в `dehydrateStateUsing()`.
   - **`SafeWidgetBoundary`** (`exception($e, $stopPropagation)` → Degraded Card без падения дашборда); запрет Livewire lazy-loading на страницах с авторизацией и секретов в `placeholder()`.
   - **White-labeling через `Str::sanitizeCssColor()`** (Filament `colors()` не санитизирует произвольный CSS).

4. **Полная ликвидация legacy-моста в [P09](../phases/P09.md):**
   - Удаляются `app/Bridge/Admin/` (8 ф.), `app/Bridge/Boot/` (6 ф.), `app/Publication/PublicationPanel.php` (+ 2 Blade), `AdminPanelPluginRegistry`, `CmsFilamentSurfaceGate`, `EditorsPage.php`, `SiteSettingsPage.php` (переносится в `SettingsCluster`) и 7 legacy `*FilamentPlugin`.

## Последствия

- **Плюсы:** единый чистый `/admin` без ручных Blade-контроллеров, реальный RBAC/аудит `AzGuard` с `enforce(true)`, устранённый скрытый `403` от `packman.panel`, предсказуемая UX-матрица от 1 сайта до Store Enterprise.
- **Цена:** обязательная миграция всех экранов на `AzGuard\Filament\Concerns\Authorizes*` и прохождение `make test-filament` на 8 ключевых негативных тестах [K08](../specs/contracts/K08-admin-filament5-ux-and-safety.md).
