# Карта адаптивной админки `/admin` (ADMIN-UX-MAP v2)

> Filament 5 + Livewire 4 + `@themeply/css` (Tailwind v4 OKLCH). Единственная панель управления для всех редакций от односайтовой CMS до Store Enterprise ([ADR-009](adr/ADR-009-adaptive-filament5-admin-panel-and-ux-contract.md), [K08](specs/contracts/K08-admin-filament5-ux-and-safety.md)).

## 1. Совместная работа `PackmanFilamentPlugin` + `AzGuardPlugin`

| Механизм | Реализация в `/admin` |
|---|---|
| `PackmanFilamentPlugin` | `PackmanFilamentPlugin::make()->guardPanel('admin')->enforce(true)` |
| `AzGuardPlugin` | `AzGuardPlugin::make()->guardPanel('admin')->enforce(true)->definitions(FilamentDefinitions::Resources)->resources(roles: true, roleGrants: true, permissionGrants: true, permissions: true, panels: true, doctor: true)` |
| Разрешение хуков | `AzGuardFilamentSecurityRegistrar` автоматически обнаруживает `PackmanFilamentServiceProvider` и пропускает дублирующие хуки — конфликта нет |
| Арбитр авторизации | `CompositeFilamentPanelPlugin` + `AzGuardFilamentSurfaceGate` (одинаковый `guardPanel('admin')` обязателен!) |
| Субъект панели | Eloquent `StaffUser extends Authenticatable implements FilamentUser, AzGuardSubject` (удовлетворяет `FilamentContext::subject()` и `EnterPanel` нативно) |
| Скоуп сайта | Eloquent `Site` + `AzGuard\Scopes\ModelAssignmentScopeDefinition::make(Site::class)` + `SiteMembership` |
| Трейты безопасности | **Все** ресурсы, страницы, виджеты и relation managers используют **`AzGuard\Filament\Concerns\Authorizes*`** (внутри используют трейты `Packman` — удовлетворяют оба плагина!) |
| Router alias | В `bootstrap/app.php` обязательно регистрируется `'packman.panel'` (предотвращает `abort(403)` из `DispatchPanelMiddleware`) |
| `strictAuthorization()` | Включён на `FilamentPanel` (`AdminPanelProvider`) |

## 2. Навигация и прогрессивное раскрытие

5 канонических групп (`AdminNavGroup`):
1. **Контент:** Страницы, Разделы/Меню, Медиатека, Публикация.
2. **Магазин** *(только при `FlexStore`)*: Каталог, Заказы, Цены/Скидки, Склад/Доставка.
3. **Коммуникации** *(только при `Forms` / `Chat`)*: Входящие формы, Чаты/Пространства.
4. **Команда и доступ** *(`AzGuard`)*: Роли, Назначения ролей, Прямые права, Реестр прав, Панели, Журнал аудита (`azguard/audit`), Doctor прав.
5. **Настройки и система:** `SettingsCluster` (6 категорий + поиск), `DeveloperCluster` (`Doctor`, `Blueprints`, Очереди и вебхуки, AI и MCP, Обновления), Расширения.

**Минимальный профиль (1 сайт, без `forms`/`store`/`chat`):** владелец видит ровно **7 пунктов меню**:
1. Главная (`FlexDashboard`)
2. Страницы
3. Меню и секции
4. Медиатека
5. Публикация
6. Команда и доступ
7. Настройки

`Site Switcher` и `Locale Switcher` полностью скрыты, пока `activeSitesCount <= 1` / `activeLocalesCount <= 1`.

## 3. Верхняя панель и `SIDEBAR_FOOTER`

- **Topbar:** `Site Switcher` (только при >1 сайте), `Locale Switcher` (только при >1 локали), `Cmd+K` (`FlexGlobalSearchProvider`), кнопка **`Публикация (N)`** (`slideOver` со списком невыпущенных изменений и сверкой impact), центр уведомлений (`core/notifications`), сгруппированное меню пользователя (`MFA`, профиль, выход).
- **`SIDEBAR_FOOTER`:** компактный статус очередей и фоновых задач (только для ролей с `system.view_health`).

## 4. Пять ключевых экранов

| Экран | Архитектура и защитные инварианты |
|---|---|
| `FlexDashboard` | Виджеты обёрнуты в `SafeWidgetBoundary` (`exception($e, $stopPropagation)` → Degraded Card без падения панели); секреты и авторизация запрещены в `placeholder()`/`boot()` |
| `PageResource` (`ListPages` + `EditPage`) | Переключение Дерево/Таблица; 2-контурный Visual Editor (авторизованное превью + дочерний `<livewire:flexcms-block-inspector :key="..." />` с `Schema::lazyLoaded()`); **запрет `@island`** вокруг инспектора и модалок; `lock_version` в `EditRecord::beforeSave()` с `$this->halt(true)`; лестница слоёв с кнопкой `operation = reset` |
| `MediaLibraryPage` + `MediaPicker` | 3-панельный проводник (`Папки` / `Сетка` / `Инспектор`); `JsComponent` для `focal_x/y` (0..1); `MediaPicker` открывается через `Action::slideOver()` (без вложенных конфликтующих модалок); повторная проверка `AzGuard` в `dehydrateStateUsing()` |
| `PublicationCluster` | Сравнение `Draft → Revision → Release`, отчёт влияния (impact) на базе CTE `jsonb_to_recordset`, откат на прошлый релиз создаёт новый монотонный `release_no` |
| `SettingsCluster` + `DeveloperCluster` | 6 категорий параметров с мгновенным поиском по ключевым словам; read-only баннер для параметров, заблокированных `.env`; `Blueprints` генерирует только `FormProposal` (0 runtime DDL) |

## 5. Требования безопасности UI

- White-labeling цветов проходит через `Str::sanitizeCssColor()`.
- Отключение Livewire lazy-loading на страницах с авторизационными проверками.
- Отзыв прав сотрудника немедленно отдаёт `403` на следующем `/livewire/update` (проверяется [J06](journeys/J06-azguard-admin-rbac-and-isolation.md)).
- Интерактивное редактирование в таблицах (`TextInputColumn`, `ToggleColumn`) запрещено в ресурсах под `AzGuard` (если не `disabled()`).
