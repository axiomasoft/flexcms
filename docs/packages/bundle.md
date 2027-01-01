# Перенос связанного сайта (SiteBundle)

[Все пакеты](README.md) · [`packages/bundle`](../../packages/bundle)

Экспортирует и восстанавливает граф документов, ссылок, форм и медиа. Для товарных данных предусмотрен отдельный `CatalogProductSink`. Перенос обычных строк описан в [Import and Export](import-export.md).

## Пример

Для продолжения прерванного импорта на целевом сайте передайте прежний идентификатор задания и тот же архив в [`SiteBundleImporter`](../../packages/bundle/src/SiteBundle/SiteBundleImporter.php).

```php
$report = $importer->importFromArchive($site, $actor, $archivePath, $jobId);
```

## Типичная ошибка и защита

Новое задание создаёт другое сопоставление идентификаторов. Проверяйте право импорта, ограничения распаковки, дайджесты секций и совпадение ссылок. Сохраняйте курсоры до завершения задания.

## Стоимость

Чтение архива и проверка файлов требуют времени и временного места на диске. Оценивайте объём после распаковки, размер крупнейшей секции и число переносимых объектов.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/bundle`](../../packages/bundle/composer.json) · `cms` · `module` |
| Провайдеры Laravel | [`Flex\Bundle\BundleServiceProvider`](../../packages/bundle/src/BundleServiceProvider.php) |
| Модуль Packman | [`Flex\Bundle\BundleModule`](../../packages/bundle/src/BundleModule.php) |
| Префикс модуля | `bnd` |
| Фасеты | `WithPermissions`, `WithSchema` |
| Права | `bundle.export`, `bundle.import`, `bundle.jobs.read` |
| Зависит от | [access](access.md) `^2.0`, [content](content.md) `self.version`, [dam](dam.md) `^2.0`, [forms](forms.md) `self.version`, [foundation](foundation.md) `^2.0`, [media](media.md) `self.version`, [publication](publication.md) `self.version`, [site](site.md) `self.version` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1`, `axiomasoft/packman-schema ^0.1`, `ext-zip *`, `php >=8.5 <8.7` |
| Конфигурация | [`flexcms.bundle`](../../packages/bundle/src/Config/ArchiveLimitsConfigSection.php) |
| Artisan | [`flex:bundle:export`](../../packages/bundle/src/Console/BundleExportCommand.php), [`flex:bundle:import`](../../packages/bundle/src/Console/BundleImportCommand.php) |

### Интерфейсы

- `Contracts` · [`CatalogProductSink`](../../packages/bundle/src/Contracts/CatalogProductSink.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`2026_12_31_000200_create_bnd_tables.php`](../../packages/bundle/database/migrations/2026_12_31_000200_create_bnd_tables.php) | `bnd_jobs`, `bnd_cursors` |

<details>
<summary>Связанные тесты (5)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Unit/Content/CmsConfigurationTest.php`](../../tests/Unit/Content/CmsConfigurationTest.php)

</details>

<!-- package-reference:end -->
