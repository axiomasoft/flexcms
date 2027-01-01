# Локали, деньги и справочники (Internationalization)

[Все пакеты](README.md) · [`core/intl`](../../core/intl)

Разрешает локаль, форматирует значения, хранит снимки валютных курсов и географические справочники. Доступные языки конкретного канала задаёт [Site](site.md).

## Пример

Передайте снимок курса и политику округления в [`CurrencyConverter`](../../core/intl/src/Currency/Contracts/CurrencyConverter.php).

```php
$receipt = $converter->convert($amount, $rateSnapshot, $policy);
```

## Типичная ошибка и защита

Повторный расчёт по текущему курсу может дать другую сумму. Сохраняйте исходный снимок и результат для воспроизводимости. Принимайте курсы из проверенного источника и валидируйте запрошенную локаль.

## Стоимость

Импорт справочника требует записи и индексации данных. Вынесите импорт из пользовательского запроса и переиспользуйте один снимок для связанных вычислений.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/intl`](../../core/intl/composer.json) · `platform` · `module` |
| Провайдеры Laravel | [`Flex\Intl\IntlServiceProvider`](../../core/intl/src/IntlServiceProvider.php), [`Flex\Intl\IntlDeferredServiceProvider`](../../core/intl/src/IntlDeferredServiceProvider.php) |
| Модуль Packman | [`Flex\Intl\IntlModule`](../../core/intl/src/IntlModule.php) |
| Префикс модуля | `int` |
| Фасеты | `WithSchema` |
| Зависит от | [foundation](foundation.md) `^2.0`, [kernel](kernel.md) `^2.0` |
| Нужен пакетам | — |
| Остальные требования | `axiomasoft/packman ^0.1`, `axiomasoft/packman-modules ^0.1.1`, `axiomasoft/packman-schema ^0.1`, `brick/math ^1.0`, `brick/money ^0.15.2`, `ext-intl *`, `ext-mbstring *`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7`, `psr/clock ^1.0` |
| Конфигурация | [`flex-intl.php`](../../core/intl/config/flex-intl.php), [`flex-intl.formatting`](../../core/intl/src/Internal/FormattingSection.php), [`flex-intl.locale`](../../core/intl/src/Internal/LocaleSection.php), [`flex-intl.money`](../../core/intl/src/Internal/MoneySection.php), [`flex-intl.reference`](../../core/intl/src/Internal/ReferenceSection.php) |

### Интерфейсы

- `Currency` · [`CurrencyConverter`](../../core/intl/src/Currency/Contracts/CurrencyConverter.php), [`CurrencyMetadata`](../../core/intl/src/Currency/Contracts/CurrencyMetadata.php), [`RateImporter`](../../core/intl/src/Currency/Contracts/RateImporter.php), [`RateProvider`](../../core/intl/src/Currency/Contracts/RateProvider.php)
- `Formatting` · [`MoneyFormatter`](../../core/intl/src/Formatting/Contracts/MoneyFormatter.php)
- `Locale` · [`LocaleResolver`](../../core/intl/src/Locale/Contracts/LocaleResolver.php), [`LocaleValidation`](../../core/intl/src/Locale/Contracts/LocaleValidation.php)
- `Territory` · [`AddressSuggestProvider`](../../core/intl/src/Territory/Contracts/AddressSuggestProvider.php), [`DatasetImporter`](../../core/intl/src/Territory/Contracts/DatasetImporter.php), [`GeographyProvider`](../../core/intl/src/Territory/Contracts/GeographyProvider.php)
- `Translation` · [`TranslationReader`](../../core/intl/src/Translation/Contracts/TranslationReader.php)

### Хранение данных

| Миграция | Создаваемые таблицы |
| --- | --- |
| [`tenant/2026_10_01_090010_create_intl_rate_snapshots.php`](../../core/intl/database/migrations/tenant/2026_10_01_090010_create_intl_rate_snapshots.php) | `intl_rate_snapshots` |
| [`tenant/2026_10_01_090020_create_intl_rate_batches.php`](../../core/intl/database/migrations/tenant/2026_10_01_090020_create_intl_rate_batches.php) | `intl_rate_batches` |
| [`tenant/2026_10_01_090030_create_intl_rate_current.php`](../../core/intl/database/migrations/tenant/2026_10_01_090030_create_intl_rate_current.php) | `intl_rate_current` |
| [`tenant/2026_10_01_090040_create_intl_reference_datasets.php`](../../core/intl/database/migrations/tenant/2026_10_01_090040_create_intl_reference_datasets.php) | `intl_reference_datasets` |
| [`tenant/2026_10_01_090050_create_intl_reference_records.php`](../../core/intl/database/migrations/tenant/2026_10_01_090050_create_intl_reference_records.php) | `intl_reference_records` |
| [`tenant/2026_10_01_090060_create_intl_reference_aliases.php`](../../core/intl/database/migrations/tenant/2026_10_01_090060_create_intl_reference_aliases.php) | `intl_reference_aliases` |
| [`tenant/2026_10_01_090070_create_intl_reference_current.php`](../../core/intl/database/migrations/tenant/2026_10_01_090070_create_intl_reference_current.php) | `intl_reference_current` |
| [`tenant/2026_10_01_090995_add_lookup_indexes.php`](../../core/intl/database/migrations/tenant/2026_10_01_090995_add_lookup_indexes.php) | — |

<details>
<summary>Связанные тесты (5)</summary>

- [`tests/Feature/Core/AssembledIntlLocaleTest.php`](../../tests/Feature/Core/AssembledIntlLocaleTest.php)
- [`tests/Unit/Core/CoreStandardizationTest.php`](../../tests/Unit/Core/CoreStandardizationTest.php)
- [`tests/Unit/Core/IntlConfigurationTest.php`](../../tests/Unit/Core/IntlConfigurationTest.php)
- [`tests/Unit/Core/RateSnapshotTest.php`](../../tests/Unit/Core/RateSnapshotTest.php)
- [`tests/Unit/Core/Search/SearchBatchHydrationAndSqlTest.php`](../../tests/Unit/Core/Search/SearchBatchHydrationAndSqlTest.php)

</details>

<!-- package-reference:end -->
