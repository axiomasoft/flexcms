# Классы 06: `core/panels`, Filament 5 и полное включение `AzGuardPlugin`

> Связанные спецификации: [ADMIN-UX-MAP.md](../../ADMIN-UX-MAP.md), [K08](../contracts/K08-admin-filament5-ux-and-safety.md), [K04](../contracts/K04-identity-azguard-and-host-security.md). Фаза: [P09](../../phases/P09.md).

## 1. Точная связка `AdminPanelProvider` (`PackmanFilamentPlugin` + `AzGuardPlugin`)

```php
// Контракт конфигурации (app/Providers/Filament/AdminPanelProvider.php)
$panel
    ->id('admin')
    ->path('admin')
    ->authGuard('staff')
    ->strictAuthorization()
    ->plugins([
        PackmanFilamentPlugin::make()
            ->guardPanel('admin')
            ->enforce(true),
        AzGuardPlugin::make()
            ->guardPanel('admin')
            ->enforce(true)
            ->definitions(FilamentDefinitions::Resources)
            ->resources(
                roles: true,
                roleGrants: true,
                permissionGrants: true,
                permissions: true,
                panels: true,
                doctor: true,
            ),
    ]);
```

**4 обязательных условия, чтобы эта конфигурация работала на 100% без падений:**
1. **`bootstrap/app.php`:** зарегистрирован router alias `'packman.panel'` (устраняет скрытый `abort(403)` из `Packman\Filament\Internal\Http\DispatchPanelMiddleware`).
2. **`AzGuard\Panels\PanelProvider` для `'admin'`:** подключает `FilamentSource::make('admin')`, `FilamentTenantResolver`, `ScopesPlugin::required(ModelAssignmentScopeDefinition::make(Site::class))->requireMembership(SiteMembership::class)` и `AuditPlugin::make()`.
3. **Субъект панели:** Eloquent `FlexCMS\Site\Models\StaffUser extends Authenticatable implements FilamentUser, AzGuardSubject` (удовлетворяет `AzGuard\Filament\Internal\Authorization\FilamentContext::subject()` и `EnterPanel`).
4. **Трейты на ВСЕХ экранах панели:** каждый `Resource`, `Page`, `Widget` и `RelationManager` использует **`AzGuard\Filament\Concerns\Authorizes{Resource,Page,Widget,RelationManager}`** (не напрямую `Packman\Filament\Concerns\Authorization\*`!). Контролируется `AzGuardSurfaceTraitArchTest`.

## 2. Новые классы `core/panels` (`CoreX\Panels\`)

| Класс | Ответственность |
|---|---|
| `Enums/AdminNavGroup` | 5 групп: `Content`, `Store`, `Communications`, `Access`, `System` |
| `Enums/SettingsCategory` | 6 категорий: `General`, `Domains`, `Localization`, `Seo`, `Mail`, `Security` |
| `Data/{PanelContribution,SettingsContribution,SlotContribution,SavedViewPreset}` | Декларативные вклады модулей из `WithPanels` |
| `Registry/PanelContributionRegistry` | Сборка вкладов из `bootstrap/cache/flex-modules.php` (прогрессивное раскрытие: 7 пунктов для min CMS) |
| `Clusters/SettingsCluster` | Поиск по ключевым словам параметров + read-only баннер `.env` |
| `Clusters/DeveloperCluster` | `Doctor`, `Blueprints` (`FormProposal`), очереди/вебхуки, аудит, AI/MCP, обновления |
| `Widgets/SafeWidgetBoundary` | `exception(Throwable $e, bool &$stopPropagation)` → Degraded Card |
| `Search/FlexGlobalSearchProvider` | `Cmd+K` с фильтрацией по текущему `Site` и `AzGuard` |
| `Pages/FlexDashboard` | Главный дашборд |

## 3. Перенос экранов и полная ликвидация legacy-моста

| Удаляется / заменяется в `P09` | Кол-во ф. | Новое место |
|---|---|---|
| `app/Bridge/Admin/*` (`AdminPanel`, `EditNode`, `RequireSite`, `ResetAuthentication`, `SitePanel`, `SiteRoutes`, 2 Blade) | 8 | `core/panels` + `packages/site` + `packages/content` `PageResource` |
| `app/Bridge/Boot/*` (`app.php`, `CapturedApplication`, `CurrentHost`, `ProfileBootPlan`, `ProfileRuntimeContextAdapter`, `ProfileServiceProvider`) | 6 | `editions/*` + `bootstrap/app.php` + `CoreX\Modules` |
| `app/Publication/PublicationPanel.php` + `views/{publication,link}.blade.php` | 3 | `PublicationCluster` + Topbar `Публикация (N)` `slideOver` |
| `app/Publication/{DisableExtensionCoordinator,ExtensionDisplay,ExtensionGateAdapter,ExtensionPublicationGuard,HideExtension,PanelChanges,PublishHome,StudioPoints}.php` | 8 | Контрактные слушатели/адаптеры внутри `packages/{extensions,publication,content}` (без `app/Publication/`!) |
| `app/Providers/PublicationBindings.php` | 1 | `ModuleDefinition` провайдеры + `bootstrap/cache/flex-modules.php` |
| `packages/sites/src/Admin/{AdminPanelPluginRegistry,CmsFilamentSurfaceGate,EditorsPage,SiteSettingsPage,SitesFilamentPlugin}.php` | 5 | `AzGuardPlugin` + `SettingsCluster` + `PanelContribution` |
| Legacy `*FilamentPlugin.php` (`Content`, `Publication`, `Media`, `Forms`, `Extensions`, `Chat`, `Storefront`) | 7 | `WithPanels` → `PanelContribution` |
| `app/Compat/LegacySites/*` (остаток кроме `storefront`/`chat` до `P10`) | — | Полностью удаляется (финальные ссылки уходят в `P10`) |

## 4. Ключевые экраны модулей на `AzGuard\Filament\Concerns\Authorizes*`

- `packages/content`: `PageResource` (`ListPages` Дерево/Таблица + `EditPage` 2-контурный Visual Editor, `<livewire:flexcms-block-inspector :key="..." />`, `Schema::lazyLoaded()`, `lock_version` в `beforeSave()`), `MenuResource`, `SectionResource`.
- `packages/publication`: `PublicationCluster` (`ReleaseListPage`, `ImpactPreviewSlideOver`, `RedirectResource`).
- `packages/media`: `MediaLibraryPage` (3-панельный + `JsComponent` `focal_x/y`), `MediaPicker` (`Action::slideOver()`, повторная проверка `AzGuard` в `dehydrateStateUsing()`).
- `packages/forms`: `FormResource`, `SubmissionResource` (замена `InboxPage`).
- `packages/extensions`: `ExtensionResource` (покупки, заявки, статус аренды).
- `packages/system`: `DoctorPage`, `UpdatesPage`, `RecoveryPage`.
