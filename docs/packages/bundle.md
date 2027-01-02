# Перенос связанного сайта (SiteBundle)

[Все пакеты](README.md) · [`packages/bundle`](../../packages/bundle)

Экспортирует и восстанавливает граф документов, ссылок, форм и медиа. Для товарных данных предусмотрен отдельный `CatalogProductSink`. Перенос обычных строк описан в [Import and Export](import-export.md).

## Одна страница без передачи доступа

Для переноса одной страницы используйте [PageDraftTransfer](../../packages/bundle/src/SiteBundle/PageDraftTransfer.php) из доверенного приложения. У каждой стороны свой привязанный контекст и свой действующий сотрудник. Новый HTTP, MCP или CLI-вход для этой операции не требуется. На источнике нужны `bundle.export` и `cms.document.read`, на получателе нужны `bundle.import` и `cms.document.write`.

```php
// Source installation
$json = $transfer->export($source, $sourceStaff, $pageHandle);

// Recipient installation, after review through a trusted channel
$localHandle = $transfer->import($target, $targetStaff, $json, $approvedDigest, $jobId);
```

Экспорт читает активный манифест и указанные в нём ревизии для текущего языка. Сверяет UUID страницы, её ключ и хеш выпуска. Новые ревизии вне выпуска пропускает. Формат `flexcms.page-text.v1` ограничен 2 МиБ и одной локалью. Допустимы основной слот `main`, плоские блоки `core.text-media` и один уровень общего пресета. В новые экземпляры записываются итоговые `heading` и `text`. Копируются адрес страницы, SEO-заголовок и описание. Проверьте текст, в том числе просто написанные в нём адреса и персональные данные. Встроенных файлов, ссылок на объекты, настроек доступа, общего документа, решения издателя и исходного ключа повтора в черновике нет. Чужой контекст в JSON описывает происхождение и не выбирает соединение получателя.

Оператор отдельно сверяет источник, выпуск, документ, локаль и содержимое. Одобренный SHA-256 точных байтов JSON передайте по доверенному каналу с указанием получателя. Значение, вычисленное из входного файла самим импортёром, позволяет обнаружить изменение после согласования. Доказательство авторства и полномочий требует отдельной проверки. Заранее сохраните нижнерегистровый UUID задания. Создание документа, первого черновика без индексации и квитанции проходит в одной транзакции. При сбое до commit не остаётся документа. После потери ответа повторите с тем же ключом, данными, сотрудником и контекстом. Повтор сверяет текущие полномочия, отпечаток команды, локальный ключ, UUID и квитанцию. Он не затрёт правки. При конфликте сверяйте задание вручную.

Перед публикацией издатель отдельно проверяет местный адрес, видимость и текст. Для изображения нужно собственное разрешение на получателе, локальный выбор или загрузка, сохранение, запечатывание и обычный выпуск. Дальнейший отзыв исходного использования не отзывает независимую местную загрузку. При общем запрете на произведение запретите копии во всех установках по независимому списку.

## Перенос графа SiteBundle V2

V2 сохраняет секции графа, байты и исторические признаки публикации, но теряет отзыв использования. Даже на повторе `ownerKind=page`, слот `p1:`, квитанции вместо прежних ID или загрузка `page-image` останавливают запись с `unverified_page_placement`. SVG не принимается. Не меняйте категорию владельца в архиве. Прежняя категория `cms.page` остаётся отдельной. Медиа импортируются приватно, размещения остаются без подтверждения, первый манифест получает пустой список размещений. Для выпуска допускается только пустой по выпускам сайт, полный граф с однозначным отображением ID и точное совпадение последних переносимых ревизий с картой активного выпуска. Это ограниченный импорт с новой авторизацией на целевом сайте. Снимок для аварийного восстановления он не заменяет.

## Пример

Запускайте импорт только из доверенной CLI-сессии с привязанным целевым сайтом. Для публикации дополнительно нужны `media.asset.read`, `cms.document.publish` и `cms.publication.publish`. Укажите действующего сотрудника через `--actor`. Проверка `--dry-run` соответствует `verifyArchive()` и проверяет целостность ZIP. Получите отдельно согласованный для этого сайта `manifest.bundleDigest` от доверенного оператора. При первом запуске передайте его через `--approved-digest`. При возобновлении и сверке результата добавьте `--job` с сохранённым идентификатором.

```php
$report = $importer->importFromArchive($site, $actor, $archivePath, $jobId, approvedDigest: $approvedDigest);
```

## Типичная ошибка и защита

Обычный дайджест не доказывает актуальность или отсутствие запретов. Доверенными считаются решение оператора и хранилище задания. Права сверяются при импорте и на повторе. Восстановление исходной видимости по архиву запрещено. После ожидания перед выпуском и при повторе проверяются приватность, активность, версия, метаданные, наличие объекта и отзыв местных файлов. При отказе остановитесь и проверьте состояние на получателе. Завершённый импорт не устраняет последующие ручные изменения.

Все шаги используют `importFromArchive()`. Ввод разобранных массивов не поддерживается. Новые задания записывают курсор `policy=private-media-v1` и `bnd_jobs.report.privateCheckpoint` с отпечатком состояния, задания, данных, сотрудника и контекста. Старый `report.checkpoint`, неполная карта и одиночные курсоры не годятся для продолжения. Прежде чем открыть доступ, [сверьте уже выполненные переносы](../operations/RECOVERY-AND-RELEASE.md).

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
