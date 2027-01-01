# Планирование и сверка схемы (Schema)

[Все пакеты](README.md) · [`core/schema`](../../core/schema)

Анализирует миграции, сравнивает каталог PostgreSQL с ожидаемым состоянием, координирует блокировки и транзакции. Команда `flex:schema` и привязка плана к профилю находятся в [Setup](setup.md).

## Пример

Разложите зарегистрированные наборы по порядку исполнения без применения DDL. [`SchemaGroupExecutor`](../../core/schema/src/Execution/SchemaGroupExecutor.php) начинает с `control`, далее идут остальные выделенные подключения, `Central` и `Tenant`.

```php
$groups = $executor->partitionByScope($sets, $setIds);
```

## Типичная ошибка и защита

Попытка мигрировать весь список на одном подключении смешивает области. Регистрируйте наборы через `SchemaSetProvider`, проверяйте расхождения и владельца таблиц до применения. Запускайте DDL только вне веб-запросов.

## Стоимость

Сверка читает системный каталог. При применении учитывайте время удержания блокировок и размер затронутых таблиц, особенно при построении индексов.

<!-- package-reference:start -->

## Сведения из кода

| Что искать | Где смотреть |
| --- | --- |
| Composer | [`flexcms/schema`](../../core/schema/composer.json) · `foundation` · `module` |
| Провайдеры Laravel | [`Flex\Schema\SchemaServiceProvider`](../../core/schema/src/SchemaServiceProvider.php) |
| Модуль Packman | — |
| Зависит от | — |
| Нужен пакетам | [setup](setup.md), [system](system.md), [chat](chat.md), [content](content.md) |
| Остальные требования | `axiomasoft/packman-schema ^0.1`, `illuminate/container ^13.0`, `illuminate/contracts ^13.0`, `illuminate/database ^13.0`, `illuminate/events ^13.0`, `illuminate/support ^13.0`, `php >=8.5 <8.7` |

### Интерфейсы

- `Contracts` · [`VendorMigrationResolver`](../../core/schema/src/Contracts/VendorMigrationResolver.php)

### Хранение данных

Миграций в пакете нет.

<details>
<summary>Связанные тесты (11)</summary>

- [`tests/Acceptance/Journey/FullCatalogEquivalenceTest.php`](../../tests/Acceptance/Journey/FullCatalogEquivalenceTest.php)
- [`tests/Feature/Chat/ChatAuditFixesTest.php`](../../tests/Feature/Chat/ChatAuditFixesTest.php)
- [`tests/Feature/Schema/SchemaGroupExecutorTest.php`](../../tests/Feature/Schema/SchemaGroupExecutorTest.php)
- [`tests/Unit/Core/SetupSchemaCommandCatalogTest.php`](../../tests/Unit/Core/SetupSchemaCommandCatalogTest.php)
- [`tests/Unit/Schema/DisposableDatabaseGuardTest.php`](../../tests/Unit/Schema/DisposableDatabaseGuardTest.php)
- [`tests/Unit/Schema/MigrationStaticAnalyzerTest.php`](../../tests/Unit/Schema/MigrationStaticAnalyzerTest.php)
- [`tests/Unit/Schema/MigrationTableNamesTest.php`](../../tests/Unit/Schema/MigrationTableNamesTest.php)
- [`tests/Unit/Schema/SchemaDiffTest.php`](../../tests/Unit/Schema/SchemaDiffTest.php)
- [`tests/Unit/Schema/SchemaEngineContractTest.php`](../../tests/Unit/Schema/SchemaEngineContractTest.php)
- [`tests/Unit/Schema/SchemaHardeningTest.php`](../../tests/Unit/Schema/SchemaHardeningTest.php)
- [`tests/Unit/Schema/SqlTokenLexerTest.php`](../../tests/Unit/Schema/SqlTokenLexerTest.php)

</details>

<!-- package-reference:end -->
