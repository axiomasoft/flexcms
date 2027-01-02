# Размещение и выдача медиа (Media Delivery)

[Все пакеты](README.md) · [`packages/media`](../../packages/media)

Управляет размещениями, пресетами, адресами и отзывом из CDN для сайта. За оригинал, преобразования и жизненный цикл файла отвечает [DAM](dam.md).

## Изображение страницы

Передайте в `PreparePagePlacements::prepareForFile` контекст сайта, ID файла, ID страницы и `new ImageLocation('ru', 'welcome', 'image')`. Пара «блок и поле» обозначает место внутри локали страницы. Для другой локали требуется своё размещение. Проверьте ссылку из фактического HTML через [сценарий приёмки](../performance/results/dam.md). Адрес строит `MediaUrlBuilder::placementUrl` только после проверки действующей квитанции.

Для `/media/placement/` и `/media/preview/` отключите статическую выдачу и кеширование на всех промежуточных узлах. PHP проверяет права доступа к источнику и получает WebP синхронно. Приведённый ниже пример относится к отдельным публичным файлам.

## Пример

Для разрешённого публичного размещения постройте версионированный адрес через [`MediaUrlBuilder`](../../packages/media/src/Delivery/MediaUrlBuilder.php). Параметры должны совпадать с подготовленным вариантом.

```php
$url = $urls->publicUrl(
    $siteHandle, $shortId, $version, $specHash, $slug, $width, $ext,
);
```

## Типичная ошибка и защита

Сборка URL сама по себе не предоставляет право на файл. Проверяйте область и видимость до выбора способа выдачи. Путь `/media/p/` предназначен только для открытых файлов. При отзыве учитывайте копии в CDN.

## Стоимость

Готовый публичный файл отдаёт Nginx напрямую. Оценивайте долю попаданий в кэш, число вариантов размеров и время очистки CDN.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/media`](../../packages/media/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Media\MediaServiceProvider`](../../packages/media/src/MediaServiceProvider.php) |
| Модуль Packman | [`Flex\Media\MediaModule`](../../packages/media/src/MediaModule.php) |
| Префикс модуля | `cme` |
| Фасеты | `WithPanelContributions`, `WithSchema` |
| Зависит от | [access](access.md) `^2.0`, [admin-kit](admin-kit.md) `^2.0`, [dam](dam.md) `^2.0`, [foundation](foundation.md) `^2.0`, [panels](panels.md) `^2.0`, [site](site.md) `@dev` |
| Нужен пакетам | [bundle](bundle.md), [publication](publication.md) |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `axiomasoft/vaulter-media ^1.0`, `filament/filament ^5.0`, `laravel/framework ^13.0`, `php >=8.5 <8.7` |
| Конфигурация | [`flexcms.media`](../../packages/media/src/Config/MediaConfigSection.php) |

### Интерфейсы

- `Delivery` · [`CdnPurgeAdapter`](../../packages/media/src/Delivery/CdnPurgeAdapter.php), [`MediaSiteContextResolver`](../../packages/media/src/Delivery/MediaSiteContextResolver.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_30_000100_create_cms_med_tables.php`](../../packages/media/database/migrations/2026_12_30_000100_create_cms_med_tables.php) | `cms_med_presets`, `cms_med_placements` |

<details>
<summary>Связанные тесты (19)</summary>

- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Arch/AuthorizationStrictnessArchTest.php`](../../tests/Arch/AuthorizationStrictnessArchTest.php)
- [`tests/Feature/Access/SecurityHardeningRegressionTest.php`](../../tests/Feature/Access/SecurityHardeningRegressionTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Feature/Core/EditionCompositionBindingsTest.php`](../../tests/Feature/Core/EditionCompositionBindingsTest.php)
- [`tests/Feature/Filament/AdminPanelPluginArchitectureTest.php`](../../tests/Feature/Filament/AdminPanelPluginArchitectureTest.php)
- [`tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php`](../../tests/Feature/Filament/AdminPanelProgressiveDisclosureTest.php)
- [`tests/Feature/Filament/AdminPanelSmokeTest.php`](../../tests/Feature/Filament/AdminPanelSmokeTest.php)
- [`tests/Feature/Media/MediaFocalCropAndCacheTest.php`](../../tests/Feature/Media/MediaFocalCropAndCacheTest.php)
- [`tests/Feature/Media/MediaGcFiveStageTest.php`](../../tests/Feature/Media/MediaGcFiveStageTest.php)
- [`tests/Feature/Media/MediaIsolationAndRevokeTest.php`](../../tests/Feature/Media/MediaIsolationAndRevokeTest.php)
- [`tests/Feature/Media/MediaPublicStaticContractTest.php`](../../tests/Feature/Media/MediaPublicStaticContractTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php`](../../tests/Feature/Publication/AuthoringAndReleaseJourneyTest.php)
- [`tests/Feature/Site/SiteRequestContextTest.php`](../../tests/Feature/Site/SiteRequestContextTest.php)
- [`tests/Unit/Content/CmsConfigurationTest.php`](../../tests/Unit/Content/CmsConfigurationTest.php)
- [`tests/Unit/Core/Panels/PanelContributionRegistryTest.php`](../../tests/Unit/Core/Panels/PanelContributionRegistryTest.php)
- [`tests/Unit/Media/MediaUrlAndFocalTest.php`](../../tests/Unit/Media/MediaUrlAndFocalTest.php)

</details>

<!-- package-reference:end -->
