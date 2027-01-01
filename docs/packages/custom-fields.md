# Версии схем и значения полей (Custom Fields)

[Все пакеты](README.md) · [`core/custom-fields`](../../core/custom-fields)

Отвечает за типизированные расширяемые поля, версии отображения в хранилище и перенос значений. Структура страниц CMS описана отдельно в [Content](content.md).

## Пример

Для таблицы записей передайте в [`FieldValues`](../../core/custom-fields/src/Values/Contracts/FieldValues.php) одну выборку записей и разрешённые поля.

```php
$batch = $fields->readMany($scope, $records, $selection);
```

## Типичная ошибка и защита

Смена типа во время записи может привести к конфликту версии. Сначала получите план через `FieldSchemas::plan`, при применении сверьте его дайджест. Проверяйте доступ к полям до построения проекции, а работу со схемой оставляйте фоновому исполнителю.

## Стоимость

Учитывайте объём переноса прежних значений и построение индексов. Пакетное чтение с узким набором полей ограничивает число запросов и объём памяти.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/custom-fields`](../../core/custom-fields/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\CustomFields\CustomFieldsServiceProvider`](../../core/custom-fields/src/CustomFieldsServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0`, [outbox](outbox.md) `^2.0` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `ext-filter *`, `ext-mbstring *`, `ext-pdo *`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-custom-fields.php`](../../core/custom-fields/config/flex-custom-fields.php) |
| Файлы Events | [`FieldSchemaChangeRequested`](../../core/custom-fields/src/Schemas/Events/FieldSchemaChangeRequested.php), [`FieldSchemaChanged`](../../core/custom-fields/src/Schemas/Events/FieldSchemaChanged.php), [`FieldValuesChanged`](../../core/custom-fields/src/Values/Events/FieldValuesChanged.php) |
| Artisan | [`flex:custom-fields:work`](../../core/custom-fields/src/Schemas/Laravel/RunFieldSchemaWorker.php) |

### Интерфейсы

- `Query` · [`FieldFilter`](../../core/custom-fields/src/Query/Contracts/FieldFilter.php)
- `Schemas` · [`DeclaredFields`](../../core/custom-fields/src/Schemas/Contracts/DeclaredFields.php), [`FieldCatalogue`](../../core/custom-fields/src/Schemas/Contracts/FieldCatalogue.php), [`FieldMetadata`](../../core/custom-fields/src/Schemas/Contracts/FieldMetadata.php), [`FieldProjectionCatalogue`](../../core/custom-fields/src/Schemas/Contracts/FieldProjectionCatalogue.php), [`FieldSchemaDependencies`](../../core/custom-fields/src/Schemas/Contracts/FieldSchemaDependencies.php), [`FieldSchemas`](../../core/custom-fields/src/Schemas/Contracts/FieldSchemas.php), [`SchemaFacts`](../../core/custom-fields/src/Schemas/Contracts/SchemaFacts.php), [`SchemaHeads`](../../core/custom-fields/src/Schemas/Contracts/SchemaHeads.php)
- `Types` · [`FieldCodec`](../../core/custom-fields/src/Types/Contracts/FieldCodec.php), [`FieldConversions`](../../core/custom-fields/src/Types/Contracts/FieldConversions.php), [`FieldConverterProvider`](../../core/custom-fields/src/Types/Contracts/FieldConverterProvider.php), [`FieldType`](../../core/custom-fields/src/Types/Contracts/FieldType.php), [`FieldTypes`](../../core/custom-fields/src/Types/Contracts/FieldTypes.php), [`FieldValueConverter`](../../core/custom-fields/src/Types/Contracts/FieldValueConverter.php)
- `Values` · [`FieldValues`](../../core/custom-fields/src/Values/Contracts/FieldValues.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_080005_create_sys_field_schema_heads.php`](../../core/custom-fields/database/migrations/tenant/2026_10_01_080005_create_sys_field_schema_heads.php) | `sys_field_schema_heads` |
| [`tenant/2026_10_01_080010_create_sys_attribute_documents.php`](../../core/custom-fields/database/migrations/tenant/2026_10_01_080010_create_sys_attribute_documents.php) | `sys_attribute_documents` |
| [`tenant/2026_10_01_080020_create_sys_attribute_write_tokens.php`](../../core/custom-fields/database/migrations/tenant/2026_10_01_080020_create_sys_attribute_write_tokens.php) | `sys_attribute_write_tokens` |
| [`tenant/2026_10_01_080050_create_sys_attribute_schema_operations.php`](../../core/custom-fields/database/migrations/tenant/2026_10_01_080050_create_sys_attribute_schema_operations.php) | `sys_attribute_schema_operations` |
| [`tenant/2026_10_01_080060_create_sys_attribute_definitions.php`](../../core/custom-fields/database/migrations/tenant/2026_10_01_080060_create_sys_attribute_definitions.php) | `sys_attribute_definitions` |
| [`tenant/2026_10_01_080070_create_sys_attribute_key_reservations.php`](../../core/custom-fields/database/migrations/tenant/2026_10_01_080070_create_sys_attribute_key_reservations.php) | `sys_attribute_key_reservations` |
| [`tenant/2026_10_01_080080_create_sys_attribute_backfills.php`](../../core/custom-fields/database/migrations/tenant/2026_10_01_080080_create_sys_attribute_backfills.php) | `sys_attribute_backfills` |

<details>
<summary>Связанные тесты (3)</summary>

- [`tests/Unit/Core/CoreStandardizationTest.php`](../../tests/Unit/Core/CoreStandardizationTest.php)
- [`tests/Unit/Core/Outbox/MessagingMigrationTest.php`](../../tests/Unit/Core/Outbox/MessagingMigrationTest.php)
- [`tests/Unit/Core/Search/SearchBatchHydrationAndSqlTest.php`](../../tests/Unit/Core/Search/SearchBatchHydrationAndSqlTest.php)

</details>

<!-- package-reference:end -->
