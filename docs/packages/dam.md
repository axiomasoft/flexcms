# Хранилище медиафайлов (Digital Asset Management)

[Все пакеты](README.md) · [`core/dam`](../../core/dam)

Управляет оригиналами, преобразованиями, привязками, отзывом и сборкой мусора в пределах арендатора. Публичные адреса сайта и размещения принадлежат [Media](media.md).

## Источник изображения страницы

`AssetUpload::PAGE_IMAGE` допускает JPEG, PNG и WebP. Исторический запрос панели распознаётся при чтении по `AssetUpload::pageImageKey(sha256)`. Сохранённые вид загрузки и хеш команды остаются прежними. Повтор с другим видом возвращает конфликт. Сверьте существующий файл и выберите его в библиотеке.

`AssetManager::lockForUse` получает уже открытую транзакцию выпуска. Реализация должна заблокировать все указанные файлы своей установки, арендатора и области в порядке ID. [Сценарий приёмки](../performance/results/dam.md) описывает проверку байтов и восстановление.

## Пример

Откройте следующую страницу библиотеки через [`AssetManager`](../../core/dam/src/Contracts/AssetManager.php) после проверки разрешения на чтение.

```php
$page = $assets->list($context, folderId: $folderId, after: $cursor, limit: 30);
```

## Типичная ошибка и защита

Прямое удаление объекта из хранилища оставляет ссылки в материалах. Проверьте использования через `AssetUsageProvider` и блокировки удаления. Для опасного содержимого применяйте штатную проверку загрузок и отдельное право на SVG.

## Стоимость

Основные затраты — декодирование, хранение оригинала и производных файлов. Отслеживайте число уникальных вариантов на файл и очередь преобразований.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/dam`](../../core/dam/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Dam\MediaServiceProvider`](../../core/dam/src/MediaServiceProvider.php) |
| Модуль Packman | [`Flex\Dam\MediaModule`](../../core/dam/src/MediaModule.php) |
| Префикс модуля | `med` |
| Фасеты | `WithPermissions`, `WithSchema` |
| Права | `media.asset.read`, `media.asset.upload_svg`, `media.asset.revoke` |
| Зависит от | [access](access.md) `^2.0`, [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0` |
| Нужен пакетам | [admin-kit](admin-kit.md), [bundle](bundle.md), [content](content.md), [media](media.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `axiomasoft/vaulter-core ^1.0`, `axiomasoft/vaulter-media ^1.0`, `enshrined/svg-sanitize ^1.1.1`, `laravel/framework ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-media.php`](../../core/dam/config/flex-media.php), [`flex-media`](../../core/dam/src/Internal/Support/MediaConfigSection.php), [`flex-media.processing`](../../core/dam/src/Internal/Support/ProcessingSection.php), [`flex-media.scanner`](../../core/dam/src/Internal/Support/ScannerSection.php), [`flex-media.conversion.thumbnail`](../../core/dam/src/Internal/Support/ThumbnailSection.php) |
| Файлы Events | [`AssetRevoked`](../../core/dam/src/Events/AssetRevoked.php) |
| Artisan | [`flex:media:replay-tombstones`](../../core/dam/src/Console/ReplayTombstonesCommand.php), [`flex:media:sweep`](../../core/dam/src/Internal/Commands/SweepMediaOperations.php) |

### Интерфейсы

- `Attachments` · [`MediaAttachments`](../../core/dam/src/Attachments/Contracts/MediaAttachments.php)
- `Contracts` · [`AssetConversionResolver`](../../core/dam/src/Contracts/AssetConversionResolver.php), [`AssetManager`](../../core/dam/src/Contracts/AssetManager.php), [`AssetPicker`](../../core/dam/src/Contracts/AssetPicker.php), [`AssetUsageProvider`](../../core/dam/src/Contracts/AssetUsageProvider.php), [`ConversionDriver`](../../core/dam/src/Contracts/ConversionDriver.php), [`DeletionBlocker`](../../core/dam/src/Contracts/DeletionBlocker.php), [`ImageProcessor`](../../core/dam/src/Contracts/ImageProcessor.php), [`MediaPolicy`](../../core/dam/src/Contracts/MediaPolicy.php)
- `Conversions` · [`ConversionOperations`](../../core/dam/src/Conversions/Contracts/ConversionOperations.php)
- `Files` · [`MediaLibrary`](../../core/dam/src/Files/Contracts/MediaLibrary.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_100010_create_med_files.php`](../../core/dam/database/migrations/tenant/2026_10_01_100010_create_med_files.php) | `med_files` |
| [`tenant/2026_10_01_100020_create_med_relations.php`](../../core/dam/database/migrations/tenant/2026_10_01_100020_create_med_relations.php) | `med_relations` |
| [`tenant/2026_10_01_100030_create_med_operations.php`](../../core/dam/database/migrations/tenant/2026_10_01_100030_create_med_operations.php) | `med_operations` |
| [`tenant/2026_10_01_100040_create_med_conversions.php`](../../core/dam/database/migrations/tenant/2026_10_01_100040_create_med_conversions.php) | `med_conversions` |
| [`tenant/2026_10_01_100995_add_lookup_indexes.php`](../../core/dam/database/migrations/tenant/2026_10_01_100995_add_lookup_indexes.php) | — |
| [`tenant/2026_12_30_100100_create_med_dam_tables.php`](../../core/dam/database/migrations/tenant/2026_12_30_100100_create_med_dam_tables.php) | `med_folders`, `med_tags`, `med_file_tags`, `med_tombstones` |

<details>
<summary>Связанные тесты (18)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Acceptance/Recovery/PitrDisasterRecoveryTest.php`](../../tests/Acceptance/Recovery/PitrDisasterRecoveryTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Feature/Core/BackgroundScheduleTest.php`](../../tests/Feature/Core/BackgroundScheduleTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Feature/Media/MediaFocalCropAndCacheTest.php`](../../tests/Feature/Media/MediaFocalCropAndCacheTest.php)
- [`tests/Feature/Media/MediaGcFiveStageTest.php`](../../tests/Feature/Media/MediaGcFiveStageTest.php)
- [`tests/Feature/Media/MediaIsolationAndRevokeTest.php`](../../tests/Feature/Media/MediaIsolationAndRevokeTest.php)
- [`tests/Feature/Media/MediaPublicStaticContractTest.php`](../../tests/Feature/Media/MediaPublicStaticContractTest.php)
- [`tests/Feature/Performance/QueryBudgetTest.php`](../../tests/Feature/Performance/QueryBudgetTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Tools/CmsMcpAndCliTest.php`](../../tests/Feature/Tools/CmsMcpAndCliTest.php)
- [`tests/Unit/Content/MediaPickerControllerTest.php`](../../tests/Unit/Content/MediaPickerControllerTest.php)
- [`tests/Unit/Core/AdminKit/MediaPickerAndColorTokenTest.php`](../../tests/Unit/Core/AdminKit/MediaPickerAndColorTokenTest.php)
- [`tests/Unit/Core/Dam/SvgSanitizerHardeningTest.php`](../../tests/Unit/Core/Dam/SvgSanitizerHardeningTest.php)
- [`tests/Unit/Media/MediaSecurityUploadTest.php`](../../tests/Unit/Media/MediaSecurityUploadTest.php)

</details>

<!-- package-reference:end -->
