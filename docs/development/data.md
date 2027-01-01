# Данные и область действия

[К списку задач](README.md) · [Инварианты и безопасность](../architecture/INVARIANTS-AND-SECURITY.md)

## 6. Добавить миграцию модуля

1. Определите единственного владельца таблиц и префикса. В [FormsModule](../../packages/forms/src/FormsModule.php) префикс `frm`, идентификатор набора `flexcms/forms:tenant`. Уникальность идентификатора формы ограничена установкой и сайтом в [миграции](../../packages/forms/database/migrations/2026_12_30_000400_create_frm_tables.php).
2. Создайте новый файл в `database/migrations/` пакета. Используйте `PackmanMigration` и переданное подключение через `$this->db()`. Не меняйте уже выпущенную миграцию. Если обязательное поле нужно для заполненной таблицы, разделите добавление совместимой колонки, заполнение данных и ужесточение ограничений.
3. Объявите `SchemaSetProvider` по [примеру Forms](../../packages/forms/src/SchemaSets.php). Согласуйте владельца, область, каталог, версию, драйвер, жизненный цикл и зависимости `prerequisiteSets`. Верните класс в `schemaSetProviders()` модуля и подключите его через `SchemaExtensions::registerProviders()` в [провайдере](../../packages/forms/src/FormsServiceProvider.php). Исключите `loadMigrationsFrom()` и DDL из обработки HTTP.
4. Проверьте SQL и порядок исполнения [SchemaGroupExecutor](../../core/schema/src/Execution/SchemaGroupExecutor.php). Сначала идёт `Dedicated` для `control`, затем `Central` и `Tenant`. Журналы `mod_central_records` и `mod_records` сохраняют разные области и при одной физической БД.

```sh
scripts/run-qa.sh exec vendor/bin/phpunit tests/Unit/Schema/MigrationStaticAnalyzerTest.php
scripts/run-qa.sh pg tests/Feature/Schema/SchemaGroupExecutorTest.php tests/Feature/Schema/TransactionalDdlRollbackTest.php
```

Для репетиции обновления возьмите копию БД и собранный профиль с проверенной картой `bootstrap/schema-map.json`. В этом окружении [flex:schema](../../core/setup/src/Schema/SetupSchemaCommand.php) принимает `--mode=plan`, `--mode=compare` и `--mode=apply`. Проверьте план и целевое подключение до применения. После применения повторите сравнение и требуйте `matches=true`.

```sh
scripts/run-qa.sh exec php artisan flex:schema --mode=plan --connection=pgsql --json
scripts/run-qa.sh exec php artisan flex:schema --mode=compare --connection=pgsql --json
```

При `missing_boot_plan` или `missing_schema_map` сначала проверьте [сборку издания](deployment.md) и привязку профиля. При переносе таблиц между областями составьте отдельный план переноса данных и журналов с проверкой количества строк. Загрузка приложения этого переноса не выполняет.

## 19. Выполнить работу в ExecutionContext

1. В вызове операции возьмите уже установленный контекст через `ContextStateHolder::require()`. На границе приложения формируйте [ExecutionContext](../../core/foundation/src/Context/ExecutionContext.php) из проверенных данных установки, приложения, арендатора, области, локали и канала. `appId` обязателен, `scope.tenantId` должен совпасть с `tenantId`, `restoreEpoch` состоит из 64 шестнадцатеричных символов в нижнем регистре.
2. Для ограниченного участка работы передайте контекст, назначение `Purpose` и функцию в [ExecutionContextRunner::run()](../../core/foundation/src/Context/ExecutionContextRunner.php). После возврата или исключения метод восстановит прежний контекст. Не храните его в статическом поле или singleton.
3. Для фонового задания сохраните `$runner->dehydrate($context)`. Передайте проекцию и **текущую** эпоху из доверенного состояния установки в `runQueueJob()`. Устаревшее задание должно вызвать `StaleEpochJobException` до выполнения действия. Отдельно восстановите исполнителя и проверьте права.

Проверьте последовательность «сайт A → исключение → сайт B» в одном процессе по [AmbientContextIsolationTest](../../tests/Feature/Core/AmbientContextIsolationTest.php) и [OctaneContextLeakTest](../../tests/Feature/Core/OctaneContextLeakTest.php).

## 20. Изолировать сайт и арендатора

1. Для CMS используйте `new ScopeDimension($tenantId, 'site', $siteId)`. [ResolveSite](../../packages/site/src/Http/ResolveSite.php) ищет активную привязку по установке, заданному приложению, нормализованному хосту и самому длинному совпадающему префиксу пути. До включения трафика завершите миграцию `app_id`. Неизвестный хост или несовместимое приложение должны дать HTTP 421.
2. В репозитории фильтруйте и чтение, и запись по установке и сайту из контекста. Пример — [FormsRepository](../../packages/forms/src/FormsRepository.php). Проверьте совпадающие локальные идентификаторы на разных сайтах. Повторите проверку при прямом обращении по идентификатору, поиске, обращении к кешу и выполнении задания.
3. Для нескольких арендаторов проверьте физическую привязку соединения в [выбранной топологии](../operations/TOPOLOGIES.md). В `modular-box` проверьте роль, RLS и сброс параметров транзакции. В `distributed` проверьте маршрутизацию к БД аккаунта и отклонение чужой привязки.

```sh
scripts/run-qa.sh pg tests/Feature/Site/AppSiteBackfillAndRoutingTest.php tests/Feature/Site/HostHeaderInjectionTest.php
scripts/run-qa.sh pg tests/Feature/Core/AssembledModularBoxTest.php tests/Feature/Core/AssembledDistributedTest.php
```

## 21. Выполнить транзакционную операцию

Пример — принять заявку ровно один раз и зафиксировать поручение на доставку.

1. Вызовите `OperationBus` до открытия собственной транзакции. [BusInTransactionGuard](../../core/operations/src/Bus/BusInTransactionGuard.php) проверяет открытые транзакции на подключениях. Внутри транзакции маршруты `wire:*` запрещены. Для явно локального исключения `#[AllowInTransaction(reason: ...)]` подтвердите локальный маршрут во всех профилях. Не используйте атрибут для обхода ошибки проектирования.
2. В обработчике проверьте полномочия, ключ идемпотентности и ожидаемую версию. В [SubmitFormOperation](../../packages/forms/src/Operations/SubmitFormOperation.php) запись и [событие](events.md) используют одно подключение. Повтор с тем же ключом и тем же вводом возвращает сохранённый результат. Для другого ввода с тем же ключом проверьте конфликт.
3. Отправку вебхука выполняйте в обработчике outbox. Проверьте откат после ошибки между записью и фиксацией транзакции, отсутствие события после отката и отсутствие второго события при повторе. Для совместного изменения прав и данных используйте [транзакцию AzGuard](../architecture/CONFIGURATION-AND-COMPOSITION.md) на переданном соединении записи.

```sh
scripts/run-qa.sh exec vendor/bin/phpunit tests/Unit/Core/Operations/OperationBusTest.php
scripts/run-qa.sh pg tests/Feature/Forms/FormIdempotencyAndRetentionTest.php
```
