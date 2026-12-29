# K08 · Адаптивная админка Filament 5, `AzGuardPlugin` и безопасность UI

- **Версия:** 2.0 · **Владелец:** `core/panels` + `app/Providers/Filament/AdminPanelProvider.php`
- **ADR:** [ADR-009](../../adr/ADR-009-adaptive-filament5-admin-panel-and-ux-contract.md)
- **UX-карта:** [ADMIN-UX-MAP.md](../../ADMIN-UX-MAP.md) · **Классы:** [06-admin-filament-azguard.md](../classes/06-admin-filament-azguard.md)
- **Маршруты:** [J03](../../journeys/J03-shared-sections-visual-editor-and-octane.md), [J06](../../journeys/J06-azguard-admin-rbac-and-isolation.md)
- **Фаза:** [P09](../../phases/P09.md)

## 1. Обязательная конфигурация `/admin`

1. `->authGuard('staff')` + `->strictAuthorization()`.
2. `PackmanFilamentPlugin::make()->guardPanel('admin')->enforce(true)` **И** `AzGuardPlugin::make()->guardPanel('admin')->enforce(true)->definitions(FilamentDefinitions::Resources)` с включёнными редакторами `roles`, `roleGrants`, `permissionGrants`, `permissions`, `panels`, `doctor`.
3. Зарегистрированный router alias **`'packman.panel'`** в `bootstrap/app.php`.
4. **100% экранов** панели (Resources, Pages, Widgets, RelationManagers) используют трейты **`AzGuard\Filament\Concerns\Authorizes*`** (контроль `AzGuardSurfaceTraitArchTest`).
5. Запрещены inline-редактируемые колонки (`TextInputColumn`, `ToggleColumn`) в ресурсах под `AzGuard` (если не `disabled()`).

## 2. Прогрессивное раскрытие и вклады модулей

- Модули регистрируют экраны исключительно через `WithPanels` → `PanelContribution`, `SettingsContribution`, `SlotContribution`.
- Односайтовая CMS без `forms`/`store`/`chat` отображает ровно **7 пунктов меню**; `Site Switcher` и `Locale Switcher` полностью скрыты.
- При подключении 2+ сайтов / локалей / `forms` / `store` / `chat` соответствующие группы и переключатели проявляются автоматически.

## 3. Безопасность Livewire 4 и Visual Editor

| Инвариант | Требование | Проверка |
|---|---|---|
| Запрет `@island` вокруг инспектора и модалок | Использовать дочерний `<livewire:flexcms-block-inspector :key="..." />` + `Schema::lazyLoaded()` | `VisualEditorBladeGuardTest` |
| Оптимистическая блокировка | `lock_version` проверяется в `EditRecord::beforeSave()` через `$this->halt(true)` до `handleRecordUpdate()`; введённые поля сохраняются | `OptimisticLockBeforeSaveTest` |
| `MediaPicker` | Открывается через `Action::slideOver()`; повторная проверка прав `AzGuard` и режима видимости в `dehydrateStateUsing()` | `MediaPickerSecurityTest` |
| Изоляция ошибок виджетов | `SafeWidgetBoundary::exception($e, $stopPropagation)` → Degraded Card без падения дашборда | `WidgetFaultIsolationTest` |
| Отзыв прав на открытой вкладке | Следующий `/livewire/update` немедленно возвращает `403` | `RevocationDuringOpenTabTest` |
| White-labeling цветов | Все пользовательские CSS-цвета проходят `Str::sanitizeCssColor()` | `ThemeColorSanitizationTest` |
| Lazy-loading и секреты | Отключён Livewire lazy-loading на страницах с авторизацией; 0 секретов в `placeholder()`/`boot()` | Code review + `AdminSecurityTest` |
