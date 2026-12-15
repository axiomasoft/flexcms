# Классы C3 и точки расширения схемы

[Контракт C3](../../product-launch/wave1/specs/C3.md) · [Решение о схеме](../../product-launch/adr/03-schema.md) · [T02](../../product-launch/wave1/tasks/T02.md) · [T07](../../product-launch/wave1/tasks/T07.md) · [Проверка результата](07-verification.md)

[Ревизии исходников](../../product-launch/synthesis/revisions.md) относятся к прочитанной реализации Packman, CoreX и поставщиков. Первый раздел описывает эти классы. Все классы FlexCMS и Studio ниже — **проект**. Внутренние классы поставщиков служат ориентирами для диагностики и тестов. Прикладной код внедряет опубликованные интерфейсы через конструктор, исключая прямую зависимость от Internal. Для каждого PHP-класса путь заканчивается его именем и `.php`, если не указан файл целиком.

## Что реально получает контейнер

### Packman Schema

Корень `packman/packages/schema/src/`, пространство `Packman\Schema`, части пути ниже совпадают с частями namespace. Владелец — Packman. Потребители — хост при регистрации, CLI при установке и обновлении, поставщики в декларациях и миграциях.

| Путь класса или контракта | Проверенные методы и зависимости | Значение для T02 |
|---|---|---|
| `Laravel/SchemaServiceProvider`, `Laravel/DatabaseRegistrar` | `register(): void` и `boot(): void` провайдера передают работу в `register(Application $app): void` и `boot(Application $app): void` регистратора | Регистрирует SchemaOwnership, TableNames, SchemaSets, SchemaMigrator. Консольные команды пакета не должны образовать параллельный маршрут применения |
| `SchemaMigrationGuard` | `isEnabled(Repository $config): bool`, `shouldAutoLoad(Container $app): bool` | Без конфигурации включено. Задать `packman.schema.auto_load_migrations=false` до регистрации, проверить каждую интеграцию отдельно |
| `Laravel/SchemaExtensions` | `register(Application $app, object\|string $extension, ?string $ownerId=null): void`, `registerProviders(Application $app, string ...$providers): void` | Регистрация WithSchema и/или тегов. `registerExtensionModuleBoundary(Application $app): void` предлагает запасную транзакцию без доказательства регистрации владельца. Проверять реальный результат mod_records |
| `Contracts/Migration/SchemaSetProvider` | `sets(): array` возвращает список `Data/Migration/SchemaSet` | Реализует пакет. Провайдер вносит путь, не вызывает migrator |
| `Data/Migration/SchemaSet` | `id(): string` возвращает `package:name`. Аргументы конструктора ниже | Проверяет имя Composer, абсолютный путь, наличие pgsql и связь Dedicated с соединением. Окончательный realpath и доверие к пакету проверяет хост |
| `Contracts/Migration/SchemaSets` | `all(): array`, `forScope(SchemaScope $scope,bool $includeModules): array`, `get(string $id): SchemaSet`, `moduleSet(string $package): ?SchemaSet` | Контейнер создаёт singleton из тегов. Получать после регистрации всех разрешённых пакетов. Последний метод ищет только Module в Tenant |
| `Internal/Migration/TaggedSchemaSets` | `__construct(iterable $providers)`, реализация четырёх методов SchemaSets | Отбрасывает наборы по отсутствующим пакетам requires до неподвижной точки, проверяет повтор ID, каталог и дубликат `scope/basename`. При одной БД для Central и Tenant нужна дополнительная межгрупповая проверка |
| `Contracts/Migration/SchemaMigrator` | `migrateSets(array $ids, ?string $connection=null): array`, `status(SchemaScope $scope, ?string $connection=null): array`, `migrate(SchemaScope $scope, ?string $connection=null, bool $includeModules=false): array` | В W1 применяется первый метод. Второй возвращает `Data/Migration/SchemaMigrationStatus` c set, applied, pending, unknown. Третий не используется для неявного расширения списка |
| `Internal/Migration/DefaultSchemaMigrator` | Внедрены SchemaSets, Laravel Migrator, DatabaseManager, замыкания границы и активного приложения. Внутренние `groups`, `run`, `legacyPrerequisite` | Проверяет единый scope явного вызова, группирует по connection. На каждую группу `usingConnection`, подготовка repository, снимок getRan, запуск и разность имён. До открытия сверить реальный журнал целиком |
| `Internal/Migration/SchemaMigrationPlan` | `batches(array $selection): array` | Уровни prerequisiteSets. Между scope и соединениями рёбра недопустимы, Platform не может зависеть от Module. Внутри уровня Laravel сортирует по имени файла, порядок массива ID не решает зависимости |
| `Contracts/Migration/ModuleMigrationBoundary` | `run(Connection $connection,string $connectionName,array $owners,Closure $run): void` | owners связывает канонические имена файлов и Composer-пакет. Передаётся только для выбранных Module |
| `Laravel/PackmanMigration` | `getConnection(): ?string`, защищённые `hasTables(): bool`, `table(string $logical): string`, `db(): Connection`, `schema(): Builder`, `create(string $logical,Closure $define): string`, `check(string $table,string $name,string $expression): void` | Владелец выбирает физическое имя явно или использует TableNames. create нормализует PK PostgreSQL. Внешняя транзакция должна охватывать и DDL, и запись Laravel |
| `Data/Compiler/TableNames`, `Data/Compiler/ConstraintNames` | `table(string $logical): string`, `connection(): ?string`, `prefix(): string`. Статические `primary`, `index`, `unique`, `foreign`, `check`, `shorten` возвращают string | Проверка физического префикса, полного имени и правила усечения до 63 байт. При штатном resolver Packman может действовать префикс pmn_, его нельзя неявно добавить к cst_ |

```php
// Состав реально существующего SchemaSet
__construct(
    string $package, string $name, SchemaScope $scope, string $path, int $version,
    array $drivers = ['pgsql'], SchemaLifecycle $lifecycle = SchemaLifecycle::Platform,
    array $requires = [], ?string $connection = null, array $prerequisiteSets = []
)
```

`Enums/SchemaScope` даёт Central, Tenant, Dedicated. `Enums/SchemaLifecycle` различает Platform и Module. В `Laravel/DatabaseRegistrar::register` захват доступности ModuleMigrationBoundary происходит при разрешении singleton мигратора. Если хост разрешил его раньше LifecycleRegistrar, поздняя регистрация может не попасть в уже построенный объект. Проверять отдельной загрузкой с нарушенным порядком.

### Packman Modules и CoreX

| Реальный путь от репозитория | Поверхность и потребитель |
|---|---|
| `packman/packages/modules/src/Data/Lifecycle/ModuleManifest.php` | `make(string $composerName): self`, `tablePrefix(string $prefix): self`, `requires(array $deps): self`. Правило префикса — две или три строчные буквы |
| `packman/packages/modules/src/Laravel/LifecycleRegistrar.php` | `register(Application $app): void` регистрирует ModulesSchemaSets, singleton ModuleMigrationBoundary и RecordsRegistrar. Связывает SchemaSets с обнаруженными модулями |
| `packman/packages/modules/src/Internal/Lifecycle/ModulesMigrationBoundary.php` | Реализация `run` через транзакцию Laravel, блокировку `pg_advisory_xact_lock(hashtext(?))` и claim. Нужен активный dispatcher подключения |
| `packman/packages/modules/src/Internal/Lifecycle/ModuleMigrationClaims.php` | `run(Closure $moduleForMigration,Closure $run): ?Throwable` слушает MigrationStarted и MigrationEnded, `schemaObjects(): array` показывает таблицы, колонки и индексы текущей схемы. Новый столбец существующей таблицы имеет отдельный claim |
| `packman/packages/modules/src/Internal/Lifecycle/DatabaseRecordsRegistrar.php` | `claim(string $module,string $recordType,string $reference,array $meta=[]): void` и `release(string $module,string $recordType,string $reference): void` за публичным `Contracts/Lifecycle/RecordsRegistrar`. Хост не подделывает запись вручную |
| `corex/packages/core/src/Database/Laravel/DatabaseRegistrar.php` | `register(Application $app): void` добавляет CoreSchemaSets через тег SchemaSetProvider. Это другой регистратор, чем Packman Schema |
| `corex/packages/access/src/AccessServiceProvider.php` | `register(): void` тегирует AccessSchemaSets. В коробке исключить tenant-cloud даже при ошибочном появлении дополнительной зависимости |
| `corex/packages/media/src/MediaServiceProvider.php`, `MediaModule.php` в том же каталоге | `register(): void` получает классы через `MediaModule::schemaSetProviders(): array`. `manifest(): ModuleManifest`, `tablePrefix(): string` задают владельца и med. Студия повторяет форму регистрации со своим префиксом |
| `corex/packages/core/src/Context/Laravel/ScopeControlSchema.php` | `install(Connection $control): void` и `upgradeLifecycle(Connection $control): void`. Выбор вызова и отдельная миграция описаны в [control](control.md) |

### Каталог деклараций на снимке

Все строки имеют `sets(): array` через SchemaSetProvider. В первом столбце дано сокращение `репозиторий/пакет/путь` для `репозиторий/packages/пакет/src/путь.php`. Имена в третьем столбце получают префикс `axiomasoft/`. Указана версия SchemaSet, не число миграций и не SemVer. Владелец пакета поставляет свой provider, хост выбирает ID через SchemaSets.

| Файл | Точное имя класса | Набор и версия |
|---|---|---|
| azguard/core/Schema/AzGuardSchemaSets | `AzGuard\Schema\AzGuardSchemaSets` | `azguard:azguard-storage` 1 |
| vaulter/core/Schema/CoreSchemaSets | `Vaulter\Schema\CoreSchemaSets` | `vaulter-core:core` 1 |
| vaulter/media/Schema/MediaSchemaSets | `Vaulter\Media\Schema\MediaSchemaSets` | `vaulter-media:media` 1 |
| packman/modules/Internal/Schema/ModulesSchemaSets | `Packman\Modules\Internal\Schema\ModulesSchemaSets` | `packman-modules:tenant` 1 |
| packman/panels/Internal/Configuration/PanelsSchemaSets | `Packman\Panels\Internal\Configuration\PanelsSchemaSets` | `packman-panels:tenant` 1 |
| corex/core/Database/Internal/CoreSchemaSets | `CoreX\Database\Internal\CoreSchemaSets` | `corex:tenant` 3 |
| corex/access/Internal/AccessSchemaSets | `CoreX\Access\Internal\AccessSchemaSets` | `corex-access:tenant` 2 |
| corex/media/Internal/MediaSchemaSets | `CoreX\Media\Internal\MediaSchemaSets` | `corex-media:tenant` 3 |
| commerz/core/Schema/CommerzSchemaSets | `Commerz\Schema\CommerzSchemaSets` | `commerz:commerz` 3 |
| commerz/catalog/Schema/CatalogSchemaSets | `Commerz\Catalog\Schema\CatalogSchemaSets` | `commerz-catalog:commerz-catalog` 2 |
| commerz/pricing/Schema/PricingSchemaSets | `Commerz\Pricing\Schema\PricingSchemaSets` | `commerz-pricing:commerz-pricing` 2 |
| commerz/inventory/Schema/InventorySchemaSets | `Commerz\Inventory\Schema\InventorySchemaSets` | `commerz-inventory:commerz-inventory` 1 |
| commerz/shipping/Schema/ShippingSchemaSets | `Commerz\Shipping\Schema\ShippingSchemaSets` | `commerz-shipping:commerz-shipping` 1 |
| commerz/sales/Schema/SalesSchemaSets | `Commerz\Sales\Schema\SalesSchemaSets` | `commerz-sales:commerz-sales` 1 |

Торговые пакеты передают конфигурацию в `CommerzSchemaSets::forPackage`. Проверить `governMigrations(Application $app): void` и `migrationPaths(Application $app): array`, проинвентаризировать уже зарегистрированные пути Laravel. `commerz/packages/core/src/Schema/CommerzMigration.php` переопределяет `getConnection` и выбор таблицы через `Commerz\Schema\TableNames::resolver()`. Совпадение имени SchemaSet ещё не гарантирует совпадение реального соединения.

## Проект исполнителя хоста

Владелец — Delivery. Корень `packages/delivery/src/Schema/`, пространство `FlexCMS\Delivery\Schema`. Эти действия вызываются локально CLI по заранее проверенному манифесту. Container не подставляет область из глобального последнего запроса.

| Файл | Вход | Внедрить и проверить |
|---|---|---|
| `PlanSchema.php` | `handle(array $setIds, string $connection): SchemaPlan` | SchemaSets и проверенный состав выпуска. Проверить граф, реальные каталоги, владельцев, хеши, коллизии и ожидаемые профили. Готовить отдельный план на физическое соединение |
| `ApplySchema.php` | `handle(SchemaPlan $plan): SchemaReport` | DatabaseManager, SchemaMigrator и CompareSchema. Под блокировкой перепроверить план, выполнить разрешённые вызовы, сверить результат. Ошибка останавливает открытие |
| `CompareSchema.php` | `handle(SchemaPlan $plan): SchemaDiff` | DatabaseManager, SchemaMigrator и ожидаемый каталог. Получить status, фактические колонки, ограничения, роли, функции, триггеры и историю. Отчёт не изменяет БД |
| `DeliverySchemaSets.php` | `sets(): array` | Два раздельных каталога прикладного Delivery и независимой обёртки `scope-control`. Объявить через SchemaSetProvider до первого разрешения SchemaSets |
| `SchemaPlan.php`, `SchemaReport.php`, `SchemaDiff.php` | Неизменяемые типы данных для этих трёх действий | В плане releaseId, connection, группы scope, ID и версия набора, список файлов и хешей, ожидаемый предыдущий и конечный каталог. В отчёте применённые имена и diff. В diff раздельно missing, extra, changed, ownerMismatch |

Для новых владельцев предлагаются `packages/{sites,content,publication,media-publication,extensions,storefront}/src/Schema/` и классы `SitesSchemaSets`, `ContentSchemaSets`, `PublicationSchemaSets`, `MediaPublicationSchemaSets`, `ExtensionsSchemaSets`, `StorefrontSchemaSets` соответственно. Каждый реализует только `sets(): array` для своего каталога. Зарегистрировать через `SchemaExtensions::registerProviders` в доверенном провайдере хоста до разрешения singleton. Принятые имена Composer и соответствие модулю закрепить в T01. Storefront отсутствует в CMS.

## Проект Studio Pickup

Владелец — студия, `packages/studio-pickup/src/`, namespace `Studio\Pickup`. Запись касается только `cst_*`. Порядок вызовов соответствует [D08A и D08B](../../product-launch/synthesis/07-16.md), граница переносимости — [D05A](../../product-launch/synthesis/01-06.md), повторы и выпуск — [D21B, D24A и D24B](../../product-launch/synthesis/21-24.md).

| Файл | Проект сигнатуры | DI, потребитель и отказ |
|---|---|---|
| `PickupModule.php` | `manifest(): ModuleManifest`, `tablePrefix(): string`, `schemaSetProviders(): array` | Манифест studio/pickup с cst, регистрация по примеру MediaModule. Повтор префикса блокирует PlanSchema |
| `Schema/PickupSchemaSets.php` | `sets(): array` | Отдаёт `studio/pickup:tenant`, Module, pgsql. Разрешение применить даёт хост. [Эскиз](../../examples/migrations/08-pickup.php.example) |
| `Types/PickupPointType.php` | `describe(): array` | Исходник PHP для сборки. Стабильные ID, допустимые типы, хранение, индексы, правила и открытые поля. Не использует БД |
| `Schema/CompilePickupType.php` | `handle(PickupPointType $type, array $previous): array` | Только инструмент студии. Проверяет базовый хеш, выдаёт нормализованный lock, diff, отдельную миграцию, правила формы и чтения. Отказ при потере поля и неизвестной версии |
| `Models/PickupPointRow.php` | `casts(): array` | Закрытая модель чтения Eloquent. PK составной. [Репозиторий](02-pickup.md) задаёт S, id, locale и ожидаемую версию в каждом изменении |
| `Queries/PreparePointSnapshot.php` | `handle(SiteScope, Viewer, CollectionKey): RecordSnapshot` | Проверка C2, пакетные выборки владельца, хеш порядка, города и фото. Результат нужен подготовке C4 |
| `Queries/ConfirmPointSnapshot.php` | `handle(SiteScope, Viewer, ExpectedSourceDigest): SnapshotCheck` | Повторный расчёт под блокировкой S в транзакции C4. Исход unchanged, source_changed либо denied |
| `Queries/ListPickupPoints.php` | `handle(SiteScope, Viewer, PointSelection): PointList` | Внедрить чтение подтверждённого снимка и политику открытых полей. Адаптер доступности только в Store. Потребители — блок и C6 |
| `Commands/BackfillDistrict.php` | `handle(SiteScope, Viewer, DistrictBatch): BatchResult` | Внедрить источник подтверждённых районов и соединение владельца. Вход — курсор (id,locale), размер и версия правил. Выход — просмотрено, записано, конфликт, спорные ID и последняя пара. После обрыва полный проход NULL |

### Проверки, которые отделяют договорённость от реализации

- [T02](../../product-launch/wave1/tasks/T02.md) опирается на `packman/packages/schema/tests/Feature/SchemaSetsPgTest.php` и `tests/Unit/SchemaMigrationGuardTest.php` того же пакета. В будущем `packages/delivery/tests/Feature/ApplySchemaTest.php` добавить две сессии, разделяемую БД Central/Tenant, Dedicated, преждевременное разрешение singleton, совпавшие имена и обрыв у отметки Laravel. Проверять не только reported applied, но и владение объектами.
- [T07](../../product-launch/wave1/tasks/T07.md) требует `packages/studio-pickup/tests/Feature/{PickupTypeDiffTest,DistrictBackfillTest,PointSnapshotTest}.php`. Два пути изменения дают байтово одинаковые производные файлы. Подмена базового хеша формы отвергается. Конфликт на 60 000 не теряет правку. Смена города либо вставка нового элемента перед первым местом между prepare и confirm приводит к source_changed. Проверить, что публичное чтение прежнего поколения не обращается к рабочим карточкам.
