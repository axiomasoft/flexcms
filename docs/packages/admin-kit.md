# Компоненты панели управления (Admin Kit)

[Все пакеты](README.md) · [`core/admin-kit`](../../core/admin-kit)

Реализует поля, страницы и виджеты Filament, формы настроек и публикацию ресурсов панели. Общие правила навигации принадлежат [Panels](panels.md), сами файлы — [DAM](dam.md).

## Пример

Для открытой обложки настройте [`MediaPickerField`](../../core/admin-kit/src/Components/MediaPickerField.php) с областью текущего редактора.

```php
$field = MediaPickerField::make('cover_id')
    ->forScope($context->scope)
    ->targetVisibility('public');
```

## Типичная ошибка и защита

Пользователь может подменить ID после выбора. Сохраните серверную валидацию при извлечении состояния поля. Собственный резолвер обязан возвращать проверенные область, видимость и решение о доступе.

## Стоимость

Повторные обновления Livewire увеличивают число обращений к библиотеке. Измеряйте загрузку формы и запросы при выборе файла. Ресурсы панели публикуйте при сборке.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/admin-kit`](../../core/admin-kit/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\AdminKit\AdminKitServiceProvider`](../../core/admin-kit/src/AdminKitServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [access](access.md) `^2.0`, [dam](dam.md) `^2.0`, [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [panels](panels.md) `^2.0`, [sdk](sdk.md) `^2.0` |
| Нужен пакетам | [content](content.md), [media](media.md), [seo](seo.md) |
| Остальные требования | `axiomasoft/azguard-filament ^2.0`, `axiomasoft/packman-filament ^0.1`, `filament/filament ^5.0`, `illuminate/auth ^13.0`, `illuminate/console ^13.0`, `illuminate/contracts ^13.0`, `illuminate/support ^13.0`, `illuminate/view ^13.0`, `livewire/livewire ^4.0`, `php >=8.5 <8.7` |
| Конфигурация | [`flexcms.brand`](../../core/admin-kit/src/Config/PanelBrandSection.php) |
| Файлы Events | [`EntityDeleted`](../../core/admin-kit/src/Events/EntityDeleted.php) |
| Artisan | [`flex:make:admin-page`](../../core/admin-kit/src/Console/MakeAdminPageCommand.php), [`flex:make:module`](../../core/admin-kit/src/Console/MakeModuleCommand.php), [`flex:admin:publish-assets`](../../core/admin-kit/src/Console/PublishAdminAssetsCommand.php) |

### Интерфейсы

- `Contracts` · [`WithAdminAssets`](../../core/admin-kit/src/Contracts/WithAdminAssets.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (9)</summary>

- [`tests/Feature/Filament/MediaPickerSecurityTest.php`](../../tests/Feature/Filament/MediaPickerSecurityTest.php)
- [`tests/Feature/Filament/SettingsClusterSearchTest.php`](../../tests/Feature/Filament/SettingsClusterSearchTest.php)
- [`tests/Feature/Seo/SeoRevisionIsolationTest.php`](../../tests/Feature/Seo/SeoRevisionIsolationTest.php)
- [`tests/Feature/Seo/SettingsFormSecretTest.php`](../../tests/Feature/Seo/SettingsFormSecretTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Unit/Core/AdminKit/AdminAssetRegistryMemoTest.php`](../../tests/Unit/Core/AdminKit/AdminAssetRegistryMemoTest.php)
- [`tests/Unit/Core/AdminKit/FormSlotCoordinatorAudienceTest.php`](../../tests/Unit/Core/AdminKit/FormSlotCoordinatorAudienceTest.php)
- [`tests/Unit/Core/AdminKit/MediaPickerAndColorTokenTest.php`](../../tests/Unit/Core/AdminKit/MediaPickerAndColorTokenTest.php)
- [`tests/Unit/Core/AdminKit/PublishAdminAssetsTest.php`](../../tests/Unit/Core/AdminKit/PublishAdminAssetsTest.php)

</details>

<!-- package-reference:end -->
