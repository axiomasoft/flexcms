# Привязка хоста и выбор сайта (Site)

[Все пакеты](README.md) · [`packages/site`](../../packages/site)

Разрешает домен и путь в рамках установки и приложения, задаёт область сайта для последующей работы. Приложения и топологию регистрирует [Runtime](runtime.md).

## Пример

Для запроса на конкретном приложении вызовите [`ResolveSite`](../../packages/site/src/Http/ResolveSite.php) с исходными хостом и путём. В HTTP-потоке это делает [TrustHostsMiddleware](../../packages/site/src/Http/TrustHostsMiddleware.php).

```php
$match = $resolver->resolve($installationId, $rawHost, $rawPath, $appId);
```

В [SiteAssignmentScope](../../packages/site/src/Scopes/SiteAssignmentScope.php) разрешение site_id ограничено установкой из ConfiguredInstallation. Задайте её до запуска провайдеров. При пустом или неверном ID область не разрешается. При повторном запросе связи из документа используйте [DocumentSite](../../packages/content/src/Models/DocumentSite.php) с ключом installation_id и site_id.

## Типичная ошибка и защита

Подстановка сайта по умолчанию при неизвестном хосте раскрывает чужой контент. Сохраняйте отказ HTTP 421 для неподходящей привязки и доверяйте прокси-заголовкам только от настроенных посредников.

## Стоимость

Для нескольких привязок учитывается наиболее специфичный путь. Проверяйте план поиска по установке, приложению и хосту, отдельно измеряйте холодное соединение.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/site`](../../packages/site/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Site\SiteServiceProvider`](../../packages/site/src/SiteServiceProvider.php) |
| Модуль Packman | [`Flex\Site\SiteModule`](../../packages/site/src/SiteModule.php) |
| Префикс модуля | `sit` |
| Фасеты | `WithPanelContributions`, `WithSchema` |
| Зависит от | [access](access.md) `^2.0`, [foundation](foundation.md) `^2.0`, [identity](identity.md) `^2.0`, [kernel](kernel.md) `^2.0`, [panels](panels.md) `^2.0`, [setup](setup.md) `^2.0` |
| Нужен пакетам | [bundle](bundle.md), [content](content.md), [forms](forms.md), [media](media.md), [publication](publication.md), [seo](seo.md) |
| Остальные требования | `axiomasoft/azguard ^2.0`, `axiomasoft/azguard-scopes ^2.0`, `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `ext-intl *`, `ext-uri *`, `filament/filament ^5.0`, `laravel/framework ^13.0`, `php >=8.5 <8.7` |

### Интерфейсы

- `Contracts` · [`SiteChannelValidator`](../../packages/site/src/Contracts/SiteChannelValidator.php), [`SiteDirectory`](../../packages/site/src/Contracts/SiteDirectory.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_16_000030_create_site_tables.php`](../../packages/site/database/migrations/2026_12_16_000030_create_site_tables.php) | `site_groups`, `site_sites`, `site_bindings` |
| [`2026_12_30_000200_add_app_id_to_site_sites.php`](../../packages/site/database/migrations/2026_12_30_000200_add_app_id_to_site_sites.php) | — |

<details>
<summary>Связанные тесты (24)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/OctaneSafetyArchTest.php`](../../tests/Arch/OctaneSafetyArchTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Core/AssembledOctaneStateTest.php`](../../tests/Feature/Core/AssembledOctaneStateTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Feature/Filament/AzGuardPluginEnabledTest.php`](../../tests/Feature/Filament/AzGuardPluginEnabledTest.php)
- [`tests/Feature/Filament/GlobalSearchHardeningTest.php`](../../tests/Feature/Filament/GlobalSearchHardeningTest.php)
- [`tests/Feature/Filament/SettingsClusterSearchTest.php`](../../tests/Feature/Filament/SettingsClusterSearchTest.php)
- [`tests/Feature/Filament/SingleEntryPointScreensTest.php`](../../tests/Feature/Filament/SingleEntryPointScreensTest.php)
- [`tests/Feature/Modules/AssembledModuleStateTest.php`](../../tests/Feature/Modules/AssembledModuleStateTest.php)
- [`tests/Feature/Publication/SiteSettingsReleaseTest.php`](../../tests/Feature/Publication/SiteSettingsReleaseTest.php)
- [`tests/Feature/Site/AppSiteBackfillAndRoutingTest.php`](../../tests/Feature/Site/AppSiteBackfillAndRoutingTest.php)
- [`tests/Feature/Site/HostHeaderInjectionTest.php`](../../tests/Feature/Site/HostHeaderInjectionTest.php)
- [`tests/Feature/Site/SiteRequestContextTest.php`](../../tests/Feature/Site/SiteRequestContextTest.php)
- [`tests/Feature/Site/StaffCustomerIsolationTest.php`](../../tests/Feature/Site/StaffCustomerIsolationTest.php)
- [`tests/Unit/Core/Foundation/ModuleInventoryTest.php`](../../tests/Unit/Core/Foundation/ModuleInventoryTest.php)
- [`tests/Unit/Core/Panels/PanelContributionRegistryTest.php`](../../tests/Unit/Core/Panels/PanelContributionRegistryTest.php)
- [`tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php`](../../tests/Unit/Core/Runtime/OctaneWorkerIsolationTest.php)
- [`tests/Unit/Site/HostNormalizerTest.php`](../../tests/Unit/Site/HostNormalizerTest.php)
- [`tests/Unit/Site/SiteCapabilitiesTest.php`](../../tests/Unit/Site/SiteCapabilitiesTest.php)
- [`tests/Unit/Site/TrustConfiguredProxiesTest.php`](../../tests/Unit/Site/TrustConfiguredProxiesTest.php)

</details>

<!-- package-reference:end -->
