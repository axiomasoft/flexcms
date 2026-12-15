# axiomasoft/packman-schema · исходные типы и методы

`packman@87c028a1e462b9c2aa41159a119f53264547c950` · `packages/schema/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Contracts

### RetiresSteps

`Contracts/Compiler/RetiresSteps.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Schema\Contracts\Compiler\RetiresSteps
  retiredSteps(): array  // L19
```

### SchemaComponent

`Contracts/Compiler/SchemaComponent.php:19` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Schema\Contracts\Compiler\SchemaComponent
  id(): string  // L22
  tables(): array  // L25
  steps(): array  // L28
  dependsOn(): array  // L31
  appliesTo(SchemaSpace $space): bool  // L37
```

### SchemaOwnership

`Contracts/Compiler/SchemaOwnership.php:16` · `проверить атрибуты в исходнике`

```php
interface Packman\Schema\Contracts\Compiler\SchemaOwnership
  declare(string $owner, array $nouns): void  // L24
  ownerOf(string $logical): ?string  // L27
  owners(): array  // L30
```

### SchemaStep

`Contracts/Compiler/SchemaStep.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Schema\Contracts\Compiler\SchemaStep
  up(SpaceSchema $schema): void  // L20
  down(SpaceSchema $schema): void  // L22
```

### ScopedSchemaOwnership

`Contracts/Compiler/ScopedSchemaOwnership.php:11` · `проверить атрибуты в исходнике`

```php
interface Packman\Schema\Contracts\Compiler\ScopedSchemaOwnership extends SchemaOwnership
  forPrefix(string $prefix): SchemaOwnership  // L13
```

### ModuleMigrationBoundary

`Contracts/Migration/ModuleMigrationBoundary.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Schema\Contracts\Migration\ModuleMigrationBoundary
  run(Connection $connection, string $connectionName, array $owners, Closure $run): void  // L22
```

### SchemaMigrator

`Contracts/Migration/SchemaMigrator.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
interface Packman\Schema\Contracts\Migration\SchemaMigrator
  migrate(SchemaScope $scope, ?string $connection = null, bool $includeModules = false): array  // L16
  migrateSets(array $ids, ?string $connection = null): array  // L22
  status(SchemaScope $scope, ?string $connection = null): array  // L25
```

### SchemaSetProvider

`Contracts/Migration/SchemaSetProvider.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Schema\Contracts\Migration\SchemaSetProvider
  sets(): array  // L15
```

### SchemaSets

`Contracts/Migration/SchemaSets.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
interface Packman\Schema\Contracts\Migration\SchemaSets
  all(): array  // L16
  forScope(SchemaScope $scope, bool $includeModules): array  // L19
  get(string $id): SchemaSet  // L21
  moduleSet(string $package): ?SchemaSet  // L23
```

## Data

### SchemaFingerprint

`Data/Compiler/SchemaFingerprint.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Schema\Data\Compiler\SchemaFingerprint
  static document(string $prefix, ?string $owner = null): array  // L29
  static verify(ConnectionInterface $connection, string $prefix, string $configPath = 'packman.schema.table_prefix', ?string $owner = null, ?Closure $ownsLegacy = null): void  // L45
```

### SchemaSpace

`Data/Compiler/SchemaSpace.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Schema\Data\Compiler\SchemaSpace
  __construct(public string $id, public bool $isDefault, public string $connection, public string $connectionPrefix, public IdStrategy $idStrategy, public string $tablePrefix, public array $tables = [], public ?array $features = null)  // L22
  feature(string $key): bool  // L33
  table(string $logical): string  // L39
  databaseTable(string $logical): string  // L45
  stateRow(): array  // L55
  fingerprint(): string  // L72
```

### SchemaMigrationStatus

`Data/Migration/SchemaMigrationStatus.php:11` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Schema\Data\Migration\SchemaMigrationStatus
  __construct(public SchemaSet $set, public array $applied, public array $pending, public array $unknown = [])  // L18
```

### SchemaSet

`Data/Migration/SchemaSet.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Schema\Data\Migration\SchemaSet
  __construct(public string $package, public string $name, public SchemaScope $scope, public string $path, public int $version, public array $drivers = ['pgsql'], public SchemaLifecycle $lifecycle = SchemaLifecycle::Platform, public array $requires = [], public ?string $connection = null, public array $prerequisiteSets = [])  // L24
  id(): string  // L49
```

## Exceptions

### SchemaSetException

`Exceptions/SchemaSetException.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Schema\Exceptions\SchemaSetException extends CodedException
  static invalidSet(string $id): self  // L22
  static invalidPrerequisite(string $set, string $reason): self  // L27
  static duplicateSet(string $id): self  // L32
  static duplicateMigration(string $name, string $first, string $second): self  // L37
  static unknownSet(string $id): self  // L42
  static unsupportedDriver(string $id, string $driver): self  // L47
  errorDescriptor(): ErrorDescriptor  // L52
```

## Internal

### SchemaWriter

`Internal/Contracts/SchemaWriter.php:17` · `проверить атрибуты в исходнике`

```php
interface Packman\Schema\Internal\Contracts\SchemaWriter
  connection(): Connection  // L19
  create(string $table, Closure $define): void  // L22
  alter(string $table, Closure $define): void  // L25
  drop(string $table): void  // L27
  createObject(SchemaObject $object): void  // L29
  dropObject(SchemaObject $object): void  // L31
  backfill(Closure $work): void  // L34
```

## Laravel

### DatabaseRegistrar

`Laravel/DatabaseRegistrar.php:35` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Schema\Laravel\DatabaseRegistrar implements PackageRegistrar
  register(Application $app): void  // L37
  boot(Application $app): void  // L99
```

### PackmanMigration

`Laravel/PackmanMigration.php:26` · `kind: SpiKind::Implement, since: '1.0'`

```php
class Packman\Schema\Laravel\PackmanMigration extends Migration
  getConnection(): ?string  // L28
```

### SchemaExtensions

`Laravel/SchemaExtensions.php:24` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Schema\Laravel\SchemaExtensions
  static register(Application $app, object|string $extension, ?string $ownerId = null): void  // L27
  static ownershipFor(SchemaOwnership $ownership, ?string $prefix): SchemaOwnership  // L64
  static registerProviders(Application $app, string ...$providers): void  // L72
  static registerExtensionModuleBoundary(Application $app): void  // L92
```

### SchemaServiceProvider

`Laravel/SchemaServiceProvider.php:13` · `проверить атрибуты в исходнике`

```php
class Packman\Schema\Laravel\SchemaServiceProvider extends ServiceProvider
  register(): void  // L26
  boot(): void  // L32
```

## Пакет

### SpaceSchema

`SpaceSchema.php:27` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Schema\SpaceSchema
  spaceId(): string  // L60
  driver(): string  // L66
  idStrategy(): IdStrategy  // L71
  table(string $logical): string  // L77
  wrapTable(string $logical): string  // L87
  name(string $logical, string $suffix): string  // L93
  create(string $logical, Closure $define): void  // L101
  alter(string $logical, Closure $define): void  // L120
  drop(string $logical): void  // L138
  key(Blueprint $table, string $column = 'id'): void  // L150
  reference(Blueprint $table, string $column, bool $nullable = false): ColumnDefinition  // L164
  actor(Blueprint $table, string $role, bool $nullable = false): void  // L178
  counter(Blueprint $table, string $column, ?int $default = 0, bool $nullable = false): ColumnDefinition  // L190
  time(Blueprint $table, string $column, bool $nullable = true): ColumnDefinition  // L198
  timestamps(Blueprint $table): void  // L203
  index(Blueprint $table, array $columns, string $suffix, ?string $algorithm = null): void  // L210
  unique(Blueprint $table, array $columns, string $suffix): void  // L216
  foreign(Blueprint $table, string|array $columns, string $logicalTarget, string $suffix, string $onDelete = 'cascade', string $references = 'id'): void  // L225
  check(Blueprint $table, string $suffix, string $expression): void  // L238
  checkIn(Blueprint $table, string $column, array $values): void  // L248
  object(string $kind, string $name, string $logical, string $up, string $down): void  // L260
  dropObject(string $kind, string $name, string $logical, string $down): void  // L272
  backfill(Closure $work): void  // L280
  stateRow(): array  // L286
```
