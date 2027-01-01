# Навигация, слоты и поиск панели (Panels)

[Все пакеты](README.md) · [`core/panels`](../../core/panels)

Регистрирует пункты меню, расширения форм и провайдеры поиска по области. Конкретные поля и страницы реализует [Admin Kit](admin-kit.md).

## Пример

Подключите декларацию модуля к [`NavigationRegistry`](../../core/panels/src/Registries/NavigationRegistry.php) и получите группы нужной панели.

```php
$navigation->registerContribution($contribution);
$groups = $navigation->groups($panelId);
```

## Типичная ошибка и защита

Ссылка на страницу может остаться доступной после скрытия пункта меню. Проверьте полномочия и контекст в самой странице. Провайдер поиска должен отфильтровать результаты для текущего субъекта.

В CMS и Agency маршрут обновления Livewire выбирает служебную cookie через UsePanelSessionCookie перед началом web-сессии. Для входа между запросами настройте постоянный драйвер сессий. После обновления пересоберите кеш маршрутов с ключом приложения той же установки и перезапустите долгоживущие процессы. С прежним кешем возможен ответ 419.

## Стоимость

Регистрация выполняется при сборке панели. Откладывайте построение URL через `NavTarget::page` и ограничивайте число результатов каждого провайдера.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/panels`](../../core/panels/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Panels\PanelsServiceProvider`](../../core/panels/src/PanelsServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [sdk](sdk.md) `^2.0` |
| Нужен пакетам | [admin-kit](admin-kit.md), [extensions](extensions.md), [identity](identity.md), [system](system.md), [chat](chat.md), [content](content.md), [forms](forms.md), [media](media.md), [publication](publication.md), [seo](seo.md), [site](site.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-panels ^0.1`, `ext-filter *`, `illuminate/contracts ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7` |

### Интерфейсы

- `Contracts` · [`ContributesToPanel`](../../core/panels/src/Contracts/ContributesToPanel.php), [`FormSlotHandler`](../../core/panels/src/Contracts/FormSlotHandler.php), [`PanelRequestGuard`](../../core/panels/src/Contracts/PanelRequestGuard.php), [`SavedViewInventory`](../../core/panels/src/Contracts/SavedViewInventory.php), [`ScopedSearchProvider`](../../core/panels/src/Contracts/ScopedSearchProvider.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (26)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/OctaneSafetyArchTest.php`](../../tests/Arch/OctaneSafetyArchTest.php)
- [`tests/Feature/Core/AssembledOctaneStateTest.php`](../../tests/Feature/Core/AssembledOctaneStateTest.php)
- [`tests/Feature/Filament/AdminKitMakeCommandsTest.php`](../../tests/Feature/Filament/AdminKitMakeCommandsTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Feature/Filament/AzGuardPluginEnabledTest.php`](../../tests/Feature/Filament/AzGuardPluginEnabledTest.php)
- [`tests/Feature/Filament/GlobalSearchHardeningTest.php`](../../tests/Feature/Filament/GlobalSearchHardeningTest.php)
- [`tests/Feature/Filament/RevocationDuringOpenTabTest.php`](../../tests/Feature/Filament/RevocationDuringOpenTabTest.php)
- [`tests/Feature/Filament/SettingsClusterSearchTest.php`](../../tests/Feature/Filament/SettingsClusterSearchTest.php)
- [`tests/Feature/Filament/SingleEntryPointScreensTest.php`](../../tests/Feature/Filament/SingleEntryPointScreensTest.php)
- [`tests/Feature/Filament/ThemeColorSanitizationTest.php`](../../tests/Feature/Filament/ThemeColorSanitizationTest.php)
- [`tests/Feature/Filament/WidgetFaultIsolationTest.php`](../../tests/Feature/Filament/WidgetFaultIsolationTest.php)
- [`tests/Feature/Seo/SeoRevisionIsolationTest.php`](../../tests/Feature/Seo/SeoRevisionIsolationTest.php)
- [`tests/Feature/Seo/SettingsFormSecretTest.php`](../../tests/Feature/Seo/SettingsFormSecretTest.php)
- [`tests/Unit/Core/AdminKit/FormSlotCoordinatorAudienceTest.php`](../../tests/Unit/Core/AdminKit/FormSlotCoordinatorAudienceTest.php)
- [`tests/Unit/Core/AdminKit/PublishAdminAssetsTest.php`](../../tests/Unit/Core/AdminKit/PublishAdminAssetsTest.php)
- [`tests/Unit/Core/Panels/FlexGlobalSearchProviderTest.php`](../../tests/Unit/Core/Panels/FlexGlobalSearchProviderTest.php)
- [`tests/Unit/Core/Panels/NavigationRegistryTest.php`](../../tests/Unit/Core/Panels/NavigationRegistryTest.php)
- [`tests/Unit/Core/Panels/OpenRegistriesAndSlotsTest.php`](../../tests/Unit/Core/Panels/OpenRegistriesAndSlotsTest.php)
- [`tests/Unit/Core/Panels/PanelContributionRegistryTest.php`](../../tests/Unit/Core/Panels/PanelContributionRegistryTest.php)
- [`tests/Unit/Core/Panels/PanelNavigationItemsTest.php`](../../tests/Unit/Core/Panels/PanelNavigationItemsTest.php)
- [`tests/Unit/Core/Panels/PanelSessionTest.php`](../../tests/Unit/Core/Panels/PanelSessionTest.php)
- [`tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php`](../../tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php)

</details>

<!-- package-reference:end -->
