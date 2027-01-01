# Установка и активация дополнений (Extensions)

[Все пакеты](README.md) · [`core/extensions`](../../core/extensions)

Обрабатывает подписанные пакеты данных, заявки и разрешения на использование в конкретной области. Включение дополнения и публикация страницы с ним — отдельные действия.

## Пример

Проверьте доступность блока для палитры через [`ReadGrant`](../../core/extensions/src/ReadGrant.php). При `null` не предлагайте размещение.

```php
$entry = $grants->palette($site, $viewer, $packageId, $roots);
```

## Типичная ошибка и защита

Одно имя пакета не фиксирует его содержимое. Сохраняйте привязку вместе с дайджестом и версией разрешения, проверяйте подпись и текущую область. Пакет данных не должен исполнять произвольный код или DDL.

## Стоимость

Проверка архива и обработка заявки могут занимать заметное время. Следите за очередью заявок и истечением аренды у фоновых работников.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/extensions`](../../core/extensions/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Extensions\ExtensionsServiceProvider`](../../core/extensions/src/ExtensionsServiceProvider.php) |
| Модуль Packman | [`Flex\Extensions\ExtensionsModule`](../../core/extensions/src/ExtensionsModule.php) |
| Префикс модуля | `ext` |
| Фасеты | `WithBlocks`, `WithDiagnostics`, `WithPanelContributions`, `WithPermissions`, `WithSchema` |
| Права | `extensions.read`, `extensions.install`, `extensions.enable`, `extensions.disable` |
| Зависит от | [access](access.md) `^2.0`, [foundation](foundation.md) `^2.0`, [identity](identity.md) `^2.0`, [kernel](kernel.md) `^2.0`, [operations](operations.md) `^2.0`, [panels](panels.md) `^2.0`, [system](system.md) `^2.0`, [trust](trust.md) `^2.0` |
| Нужен пакетам | [content](content.md), [publication](publication.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `filament/filament ^5.0`, `php >=8.5 <8.7` |
| Конфигурация | [`flex-extensions.php`](../../core/extensions/config/flex-extensions.php) |
| Artisan | [`flex:extensions:run`](../../core/extensions/src/Console/RunRequests.php) |
| Блоки | [`Notice`](../../core/extensions/blocks/Notice/Definition.php) |

### Интерфейсы

- `Contracts` · [`DisablePackageAction`](../../core/extensions/src/Contracts/DisablePackageAction.php), [`DocumentPlacementPort`](../../core/extensions/src/Contracts/DocumentPlacementPort.php), [`PublicationHeadReader`](../../core/extensions/src/Contracts/PublicationHeadReader.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_30_000300_create_ext_tables.php`](../../core/extensions/database/migrations/2026_12_30_000300_create_ext_tables.php) | `ext_packages`, `ext_purchases`, `ext_scope_grants`, `ext_requests` |

<details>
<summary>Связанные тесты (16)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Feature/Access/AssembledAuthorizationTest.php`](../../tests/Feature/Access/AssembledAuthorizationTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Extensions/AssembledExtensionWorkerTest.php`](../../tests/Feature/Extensions/AssembledExtensionWorkerTest.php)
- [`tests/Feature/Extensions/ExtensionDataNoDdlTest.php`](../../tests/Feature/Extensions/ExtensionDataNoDdlTest.php)
- [`tests/Feature/Extensions/ExtensionEnableNoAutoPublishTest.php`](../../tests/Feature/Extensions/ExtensionEnableNoAutoPublishTest.php)
- [`tests/Feature/Extensions/ExtensionLeaseCasTest.php`](../../tests/Feature/Extensions/ExtensionLeaseCasTest.php)
- [`tests/Feature/Extensions/ExtensionPendingUniqueTest.php`](../../tests/Feature/Extensions/ExtensionPendingUniqueTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Feature/Filament/SingleEntryPointScreensTest.php`](../../tests/Feature/Filament/SingleEntryPointScreensTest.php)
- [`tests/Feature/Modules/AssembledModuleStateTest.php`](../../tests/Feature/Modules/AssembledModuleStateTest.php)
- [`tests/Unit/Core/Panels/PanelContributionRegistryTest.php`](../../tests/Unit/Core/Panels/PanelContributionRegistryTest.php)
- [`tests/Unit/Extensions/HandlerPolicyTest.php`](../../tests/Unit/Extensions/HandlerPolicyTest.php)
- [`tests/Unit/Extensions/PackageStoreOptionsTest.php`](../../tests/Unit/Extensions/PackageStoreOptionsTest.php)

</details>

<!-- package-reference:end -->
