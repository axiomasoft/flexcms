# Перенос связанного сайта (SiteBundle)

[Все пакеты](README.md) · [`packages/bundle`](../../packages/bundle)

Экспортирует и восстанавливает граф документов, ссылок, форм и медиа. Для товарных данных предусмотрен отдельный `CatalogProductSink`. Перенос обычных строк описан в [Import and Export](import-export.md).

## Перенос изображений страницы

SiteBundle V2 не передаёт отзыв размещения. При наличии `ownerKind=page` импорт, включая повтор с курсором, останавливается с `unverified_page_placement` до начала записи. Самостоятельная проверка целостности архива не подтверждает права. Сверьте уже выполненные задания, исторические подтверждения и журнал запретов до открытия выдачи на получателе. Не исправляйте архив заменой владельца. Подробности в [порядке перехода](../performance/results/dam.md).

## Пример

Для продолжения прерванного импорта на целевом сайте передайте прежний идентификатор задания и тот же архив в [`SiteBundleImporter`](../../packages/bundle/src/SiteBundle/SiteBundleImporter.php).

```php
$report = $importer->importFromArchive($site, $actor, $archivePath, $jobId);
```

## Типичная ошибка и защита

Новое задание создаёт другое сопоставление идентификаторов. Проверяйте право импорта, ограничения распаковки, дайджесты секций и совпадение ссылок. Сохраняйте курсоры до завершения задания.

Импорт запускают из доверенной CLI-сессии с привязанным целевым сайтом. Параметр `--actor` задаёт исполнителя, доступ к самой команде ограничивает оператор. Вызов `verifyArchive()` соответствует проверке `--dry-run`. Внутренний вход `import(..., rawVerified: ...)` для разобранных массивов удалён. Если в приложении есть собственный вызов, перед обновлением переведите его на ZIP v2 и `importFromArchive()`. Формат файлов и `bnd_jobs.report.checkpoint` прежний.

В `runImport()` найдите место нового шага обработки существующего архива. Добавление обязательной секции ZIP меняет [BundleManifestV2::SECTIONS](../../packages/bundle/src/SiteBundle/BundleManifestV2.php) и проверку готовых заданий в ImportProgress. До такой правки спланируйте версию формата и проверьте чтение старых архивов и повтор завершённых заданий. [ImportProgress::commitSection](../../packages/bundle/src/SiteBundle/ImportProgress.php) пропускает готовые секции и фиксирует данные вместе с картой ID и курсором в одной транзакции. Обработчик `afterSection` вызывается после выхода из неё. Сбой обработчика после выпуска оставляет задание завершённым. При потере ответа передайте тот же `--job`, иначе автоматический поиск найдёт только незавершённое задание. Не запускайте несколько исполнителей одного задания одновременно.

Старые завершённые задания без контрольной точки сохраняют итоговые счётчики в `bnd_jobs.report`. При повторе с `--job` импортёр выбрасывает `BundleException` со статусом 409 и кодом `checkpoint_unavailable` без записей. Этот статус относится к исключению, CLI завершится с ошибкой. Для прерванного задания с курсорами и без контрольной точки то же правило действует при явном и автоматическом продолжении. По счётчикам нельзя восстановить соответствие ID. Проверьте уже созданные документы и выпуск на целевом сайте. Не создавайте новое задание для восстановления ответа. Перед обновлением сверьте прерванные импорты старых установок вручную. Даже отсутствие курсоров не доказывает, что старый процесс не успел записать часть данных.

Проверка порядка, отказов и повтора — `scripts/run-qa.sh pg tests/Feature/Bundle`.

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
<summary>Связанные тесты (6)</summary>

- [`tests/Acceptance/EcosystemUnificationAcceptanceTest.php`](../../tests/Acceptance/EcosystemUnificationAcceptanceTest.php)
- [`tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php`](../../tests/Acceptance/Journey/PlatformEndToEndJourneysTest.php)
- [`tests/Feature/Bundle/AssembledBundleImportTest.php`](../../tests/Feature/Bundle/AssembledBundleImportTest.php)
- [`tests/Feature/Bundle/SiteBundleRoundTripTest.php`](../../tests/Feature/Bundle/SiteBundleRoundTripTest.php)
- [`tests/Feature/Publication/AssembledPublishReleaseTest.php`](../../tests/Feature/Publication/AssembledPublishReleaseTest.php)
- [`tests/Unit/Content/CmsConfigurationTest.php`](../../tests/Unit/Content/CmsConfigurationTest.php)

</details>

<!-- package-reference:end -->
