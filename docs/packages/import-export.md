# Пакетный обмен записями (Import and Export)

[Все пакеты](README.md) · [`core/import-export`](../../core/import-export)

Переносит записи ограниченными порциями, хранит курсоры, ошибки строк и состояние заданий. Для связанного графа сайта с медиа используйте [SiteBundle](bundle.md).

## Пример

Выполните один шаг через [`TransferRunner`](../../core/import-export/src/Contracts/TransferRunner.php). Результат и ошибки доступны через `TransferResultReader`.

```php
$receipt = $runner->step($scope, $transfer, $stepToken);
```

## Типичная ошибка и защита

После разрыва связи повторная вставка может создать дубликаты. Сверяйте результат по токену записи через `TransferSink::lookup`. Зафиксируйте допустимые столбцы и область до экспорта, ограничьте доступ к файлам ошибок.

## Стоимость

Настройте `TransferLimits` по максимальному размеру строки и числу записей. Сравнивайте память на порцию и время фиксации шага.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/import-export`](../../core/import-export/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\ImportExport\ImportExportServiceProvider`](../../core/import-export/src/ImportExportServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-schema ^0.1`, `illuminate/database ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-import-export.php`](../../core/import-export/config/flex-import-export.php) |

### Интерфейсы

- `Contracts` · [`CancellationSignal`](../../core/import-export/src/Contracts/CancellationSignal.php), [`ExportPublications`](../../core/import-export/src/Contracts/ExportPublications.php), [`ExportRunner`](../../core/import-export/src/Contracts/ExportRunner.php), [`ExportSchemaWitness`](../../core/import-export/src/Contracts/ExportSchemaWitness.php), [`ExportSource`](../../core/import-export/src/Contracts/ExportSource.php), [`ImportExportFactory`](../../core/import-export/src/Contracts/ImportExportFactory.php), [`RecordMapper`](../../core/import-export/src/Contracts/RecordMapper.php), [`TransferResultReader`](../../core/import-export/src/Contracts/TransferResultReader.php), [`TransferRunner`](../../core/import-export/src/Contracts/TransferRunner.php), [`TransferSink`](../../core/import-export/src/Contracts/TransferSink.php), [`TransferSource`](../../core/import-export/src/Contracts/TransferSource.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_130010_create_xfer_jobs.php`](../../core/import-export/database/migrations/tenant/2026_10_01_130010_create_xfer_jobs.php) | `xfer_jobs` |
| [`tenant/2026_10_01_130020_create_xfer_rows.php`](../../core/import-export/database/migrations/tenant/2026_10_01_130020_create_xfer_rows.php) | `xfer_rows` |
| [`tenant/2026_10_01_130030_create_xfer_refs.php`](../../core/import-export/database/migrations/tenant/2026_10_01_130030_create_xfer_refs.php) | `xfer_refs` |
| [`tenant/2026_10_01_130040_create_xfer_outbox.php`](../../core/import-export/database/migrations/tenant/2026_10_01_130040_create_xfer_outbox.php) | `xfer_outbox` |
| [`tenant/2026_10_01_130050_create_xfer_export_manifests.php`](../../core/import-export/database/migrations/tenant/2026_10_01_130050_create_xfer_export_manifests.php) | `xfer_export_manifests` |
| [`tenant/2026_10_01_130060_create_xfer_export_parts.php`](../../core/import-export/database/migrations/tenant/2026_10_01_130060_create_xfer_export_parts.php) | `xfer_export_parts` |
| [`tenant/2026_10_01_130070_create_xfer_steps.php`](../../core/import-export/database/migrations/tenant/2026_10_01_130070_create_xfer_steps.php) | `xfer_steps` |
| [`tenant/2026_10_01_130995_add_lookup_indexes.php`](../../core/import-export/database/migrations/tenant/2026_10_01_130995_add_lookup_indexes.php) | — |

<details>
<summary>Связанные тесты (1)</summary>

- [`tests/Unit/Core/CoreStandardizationTest.php`](../../tests/Unit/Core/CoreStandardizationTest.php)

</details>

<!-- package-reference:end -->
