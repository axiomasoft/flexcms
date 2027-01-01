# Поисковые проекции и индексы (Search)

[Все пакеты](README.md) · [`core/search`](../../core/search)

Получает кандидатов из индекса и связывает их с проекциями владельцев. Управляет поколениями индекса, обновлением и перестроением. Данные страницы после выпуска поставляет [Publication](publication.md).

## Пример

Запросите страницу выдачи через [`Search`](../../core/search/src/Query/Contracts/Search.php) с областью текущего субъекта.

```php
$page = $search->query($scope, $query);
```

## Типичная ошибка и защита

В индексе может остаться документ, доступ к которому уже отозван. Применяйте актуальные правила видимости при формировании результатов и подсчётов. Не выводите необработанные данные драйвера.

## Стоимость

Измеряйте число кандидатов на видимый результат и количество SQL-запросов для получения данных. Используйте пакетные проекции. При перестроении заложите место для одновременного хранения поколений.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/search`](../../core/search/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Search\SearchServiceProvider`](../../core/search/src/SearchServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-schema ^0.1`, `ext-filter *`, `ext-openssl *`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-search-custom-fields.php`](../../core/search/config/flex-search-custom-fields.php), [`flex-search-intl.php`](../../core/search/config/flex-search-intl.php), [`flex-search.php`](../../core/search/config/flex-search.php) |
| Artisan | [`flex:search:work`](../../core/search/src/Index/Laravel/RunIndexWorker.php) |

### Интерфейсы

- `Index` · [`ActiveGenerations`](../../core/search/src/Index/Contracts/ActiveGenerations.php), [`IndexDriver`](../../core/search/src/Index/Contracts/IndexDriver.php), [`IndexLookupAccess`](../../core/search/src/Index/Contracts/IndexLookupAccess.php), [`IndexNamespaceExclusion`](../../core/search/src/Index/Contracts/IndexNamespaceExclusion.php), [`IndexRemovalEvidence`](../../core/search/src/Index/Contracts/IndexRemovalEvidence.php), [`IndexWorker`](../../core/search/src/Index/Contracts/IndexWorker.php)
- `Integration` · [`FieldSearchSubscriber`](../../core/search/src/Integration/CustomFields/Invalidation/Contracts/FieldSearchSubscriber.php), [`BatchLocalizedSearchValues`](../../core/search/src/Integration/Intl/Contracts/BatchLocalizedSearchValues.php), [`LocalizedSearchValues`](../../core/search/src/Integration/Intl/Contracts/LocalizedSearchValues.php), [`SavedViewLabelReader`](../../core/search/src/Integration/Intl/Contracts/SavedViewLabelReader.php)
- `Lane` · [`SearchInvalidations`](../../core/search/src/Lane/Contracts/SearchInvalidations.php), [`SearchMappingInvalidations`](../../core/search/src/Lane/Contracts/SearchMappingInvalidations.php)
- `Postgres` · [`PostgresCorpus`](../../core/search/src/Postgres/Contracts/PostgresCorpus.php), [`PostgresSnapshotAuthority`](../../core/search/src/Postgres/Contracts/PostgresSnapshotAuthority.php)
- `Projection` · [`BatchSearchProjectionContributor`](../../core/search/src/Projection/Contracts/BatchSearchProjectionContributor.php), [`ProjectionFilter`](../../core/search/src/Projection/Contracts/ProjectionFilter.php), [`ProjectionSnapshotCapabilities`](../../core/search/src/Projection/Contracts/ProjectionSnapshotCapabilities.php), [`SearchProjectionContributor`](../../core/search/src/Projection/Contracts/SearchProjectionContributor.php), [`SearchSource`](../../core/search/src/Projection/Contracts/SearchSource.php)
- `Query` · [`CandidateDriver`](../../core/search/src/Query/Contracts/CandidateDriver.php), [`ExactCandidateDriver`](../../core/search/src/Query/Contracts/ExactCandidateDriver.php), [`LiveCandidateDriver`](../../core/search/src/Query/Contracts/LiveCandidateDriver.php), [`Search`](../../core/search/src/Query/Contracts/Search.php), [`SearchDriverRegistry`](../../core/search/src/Query/Contracts/SearchDriverRegistry.php), [`SearchMetadata`](../../core/search/src/Query/Contracts/SearchMetadata.php)
- `Rebuild` · [`RebuildWorker`](../../core/search/src/Rebuild/Contracts/RebuildWorker.php), [`SearchRebuilds`](../../core/search/src/Rebuild/Contracts/SearchRebuilds.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_120010_create_srch_lanes.php`](../../core/search/database/migrations/tenant/2026_10_01_120010_create_srch_lanes.php) | `srch_lanes` |
| [`tenant/2026_10_01_120020_create_srch_dirty.php`](../../core/search/database/migrations/tenant/2026_10_01_120020_create_srch_dirty.php) | `srch_dirty` |
| [`tenant/2026_10_01_120030_create_srch_rebuilds.php`](../../core/search/database/migrations/tenant/2026_10_01_120030_create_srch_rebuilds.php) | `srch_rebuilds` |
| [`tenant/2026_10_01_120040_create_srch_generations.php`](../../core/search/database/migrations/tenant/2026_10_01_120040_create_srch_generations.php) | `srch_generations` |
| [`tenant/2026_10_01_120050_create_srch_submissions.php`](../../core/search/database/migrations/tenant/2026_10_01_120050_create_srch_submissions.php) | `srch_submissions` |
| [`tenant/2026_10_01_120060_add_search_mapping_request_evidence.php`](../../core/search/database/migrations/tenant/2026_10_01_120060_add_search_mapping_request_evidence.php) | — |

<details>
<summary>Связанные тесты (7)</summary>

- [`tests/Feature/Core/AssembledOutboxDeliveryTest.php`](../../tests/Feature/Core/AssembledOutboxDeliveryTest.php)
- [`tests/Feature/Core/SearchAndSettingsIndexPlanPg17Test.php`](../../tests/Feature/Core/SearchAndSettingsIndexPlanPg17Test.php)
- [`tests/Unit/Core/CorePackagesSmokeTest.php`](../../tests/Unit/Core/CorePackagesSmokeTest.php)
- [`tests/Unit/Core/CoreStandardizationTest.php`](../../tests/Unit/Core/CoreStandardizationTest.php)
- [`tests/Unit/Core/EditionManifestTest.php`](../../tests/Unit/Core/EditionManifestTest.php)
- [`tests/Unit/Core/Search/SearchBatchHydrationAndSqlTest.php`](../../tests/Unit/Core/Search/SearchBatchHydrationAndSqlTest.php)
- [`tests/Unit/Publication/PublishedPageSearchTest.php`](../../tests/Unit/Publication/PublishedPageSearchTest.php)

</details>

<!-- package-reference:end -->
