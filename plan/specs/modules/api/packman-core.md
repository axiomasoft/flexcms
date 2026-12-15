# axiomasoft/packman · исходные типы и методы

`packman@87c028a1e462b9c2aa41159a119f53264547c950` · `packages/core/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Config

### ConfigReader

`Config/Contracts/ConfigReader.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
interface Packman\Config\Contracts\ConfigReader
  path(): string  // L21
  context(): CompileContext  // L23
  has(string $key): bool  // L25
  string(string $key, string $default, bool $allowEmpty = false, ?string $pattern = null, string $doc = ''): string  // L28
  nullableString(string $key, ?string $default = null, string $doc = ''): ?string  // L30
  int(string $key, int $default, int $min, int $max, string $doc = ''): int  // L32
  nullableInt(string $key, ?int $default, int $min, int $max, string $doc = ''): ?int  // L34
  float(string $key, float $default, float $min, float $max, string $doc = ''): float  // L36
  bool(string $key, bool $default, string $doc = ''): bool  // L38
  unsafeBool(string $key, string $doc = ''): bool  // L40
  oneOf(string $key, string $default, array $allowed, string $doc = ''): string  // L43
  stringList(string $key, array $default, ?array $allowed = null, string $doc = ''): array  // L50
  intList(string $key, array $default, int $min, int $max, bool $nonEmpty = true, string $doc = ''): array  // L56
  stringMap(string $key, array $default, string $doc = ''): array  // L62
  stringListMap(string $key, array $default = [], ?array $allowedKeys = null, ?array $allowedValues = null, string $doc = ''): array  // L70
  intMap(string $key, array $default, int $min, int $max, ?array $allowedKeys = null, string $doc = ''): array  // L77
  className(string $key, string $default, string $parent, string $doc = ''): string  // L87
  nullableClassName(string $key, ?string $default, string $parent, string $doc = ''): ?string  // L97
  classList(string $key, array $default, string $parent, string $doc = ''): array  // L107
  each(string $key, callable $compile, string $doc = ''): array  // L117
  subtree(string $key, array $default = [], string $doc = ''): array  // L125
  fail(string $key, string $message): void  // L127
```

### ConfigReportSectionInterface

`Config/Contracts/ConfigReportSectionInterface.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Config\Contracts\ConfigReportSectionInterface
  order(): int  // L14
  options(): array  // L17
  secretKeys(): array  // L20
  secretDefaults(): array  // L23
  drivers(): array  // L26
  adapters(): array  // L29
```

### ConfigSection

`Config/Contracts/ConfigSection.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Config\Contracts\ConfigSection
  key(): string  // L17
  settingsClass(): string  // L20
  compile(ConfigReader $config): object  // L22
```

### OptionsFactory

`Config/Contracts/OptionsFactory.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Config\Contracts\OptionsFactory
  static fromArray(array $config, string $path): self  // L14
```

### RuntimeConfigCheck

`Config/Contracts/RuntimeConfigCheck.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Config\Contracts\RuntimeConfigCheck
  violations(bool $production): array  // L14
```

### SettingsLookup

`Config/Contracts/SettingsLookup.php:11` · `kind: SpiKind::Call, since: '1.0'`

```php
interface Packman\Config\Contracts\SettingsLookup
  get(string $class): object  // L19
```

### CompileContext

`Config/Data/CompileContext.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Config\Data\CompileContext
  __construct(public string $environment, public string $defaultConnection, public array $connections, public ?string $userModelFallback, public bool $allowUnsafe, public array $connectionIdentities = [], public array $connectionPrefixes = [], public string $appName = 'Laravel', public array $extras = [])  // L23
  isProduction(): bool  // L35
  toArray(): array  // L53
```

### SectionRegistrar

`Config/Internal/SectionRegistrar.php:18` · `проверить атрибуты в исходнике`

```php
class Packman\Config\Internal\SectionRegistrar
  static register(Application $app, string ...$sections): void  // L25
  static bindSettings(Application $app, string ...$sections): void  // L56
```

### ConfigRegistrar

`Config/Laravel/ConfigRegistrar.php:22` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Config\Laravel\ConfigRegistrar implements PackageRegistrar
  register(Application $app): void  // L25
  boot(Application $app): void  // L68
```

### ConfigSectionRegistration

`Config/Laravel/ConfigSectionRegistration.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Config\Laravel\ConfigSectionRegistration
  static register(Application $app, string ...$sections): void  // L23
  static bindSettings(Application $app, string ...$sections): void  // L29
  static own(Application $app, string $root, Closure $validate): void  // L35
  static owned(Application $app): array  // L41
  static assertKnownKeys(Application $app, array $config): void  // L47
  static registerValidator(Application $app, string $id, Closure $validator): void  // L57
```

### ConfigurationValidator

`Config/Laravel/ConfigurationValidator.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Config\Laravel\ConfigurationValidator
  add(string $path, string $message): void  // L17
  rejectUnknownKeys(array $config, array $allowedKeys, string $path): void  // L28
  failIfAny(): void  // L47
```

### ConfiguredImplementation

`Config/Laravel/ConfiguredImplementation.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Config\Laravel\ConfiguredImplementation
  static resolve(Application $app, string $contract, string $implementation): object  // L23
```

### RuntimeConfigGate

`Config/Laravel/RuntimeConfigGate.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Config\Laravel\RuntimeConfigGate
  static install(Application $app): void  // L43
  static assert(Application $app): void  // L61
  static violations(Application $app, bool $production): array  // L71
```

## Context

### ActorResolverInterface

`Context/Contracts/ActorResolverInterface.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Context\Contracts\ActorResolverInterface
  current(): ActorRef  // L14
```

### ContextResolverInterface

`Context/Contracts/ContextResolverInterface.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Context\Contracts\ContextResolverInterface
  current(): ?ContextScopeInterface  // L13
```

### ContextScopeInterface

`Context/Contracts/ContextScopeInterface.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Context\Contracts\ContextScopeInterface
  id(): string  // L13
```

## Data

### JsonDocumentCast

`Data/Laravel/JsonDocumentCast.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Data\Laravel\JsonDocumentCast implements CastsAttributes
  get(Model $model, string $key, mixed $value, array $attributes): ?JsonDocument  // L22
  set(Model $model, string $key, mixed $value, array $attributes): ?string  // L43
```

### JsonDocuments

`Data/Laravel/JsonDocuments.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Data\Laravel\JsonDocuments
  static capture(mixed $value): JsonDocument  // L16
  static nullable(mixed $value): ?JsonDocument  // L25
  static optionalArray(?JsonDocument $value): ?array  // L31
  static map(JsonDocument $value): array  // L37
  static optionalMap(?JsonDocument $value): ?array  // L52
  static list(JsonDocument $value): array  // L58
  static maps(JsonDocument $value): array  // L70
  static decode(JsonDocument $value): mixed  // L90
  static array(JsonDocument $value): array  // L96
  static decodeTree(array $value): array  // L111
```

## Doctor

### DoctorCheck

`Doctor/Contracts/DoctorCheck.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Doctor\Contracts\DoctorCheck
  key(): string  // L19
  title(): string  // L21
  run(DoctorContext $context): array  // L24
```

### DoctorRegistryContract

`Doctor/Contracts/DoctorRegistryContract.php:10` · `проверить атрибуты в исходнике`

```php
interface Packman\Doctor\Contracts\DoctorRegistryContract
  all(): array  // L13
  matching(array $prefixes): array  // L19
  unmatched(array $prefixes): array  // L25
  healthChecks(): array  // L28
```

### HealthCheck

`Doctor/Contracts/HealthCheck.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Doctor\Contracts\HealthCheck
  code(): string  // L18
  requiresDatabase(): bool  // L20
  slice(DoctorContext $context): array  // L23
```

### DoctorChecks

`Doctor/Laravel/DoctorChecks.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Doctor\Laravel\DoctorChecks
  static register(Application $app, string ...$checks): void  // L26
  static registerHealthChecks(Application $app, string ...$checks): void  // L43
```

### DoctorRegistrar

`Doctor/Laravel/DoctorRegistrar.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Doctor\Laravel\DoctorRegistrar implements PackageRegistrar
  register(Application $app): void  // L25
```

## Errors

### DescribesError

`Errors/Contracts/DescribesError.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Errors\Contracts\DescribesError
  errorDescriptor(): ErrorDescriptor  // L14
```

### ErrorCode

`Errors/Contracts/ErrorCode.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Errors\Contracts\ErrorCode
  value(): string  // L13
```

### ProblemDefinitionProvider

`Errors/Contracts/ProblemDefinitionProvider.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Errors\Contracts\ProblemDefinitionProvider
  definitions(): iterable  // L15
```

### ProblemRegistry

`Errors/Contracts/ProblemRegistry.php:12` · `проверить атрибуты в исходнике`

```php
interface Packman\Errors\Contracts\ProblemRegistry
  get(ErrorCode $code): ProblemDefinition  // L14
  fromWire(string $code): ProblemDefinition  // L16
  owner(ErrorCode $code): string  // L18
  assertOccurrence(ErrorDescriptor $descriptor, ?int $status = null): void  // L20
  all(): array  // L23
```

### CodedException

`Errors/Exceptions/CodedException.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
class Packman\Errors\Exceptions\CodedException extends RuntimeException implements DescribesError
  errorDescriptor(): ErrorDescriptor  // L17
```

### ErrorsRegistrar

`Errors/Laravel/ErrorsRegistrar.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Errors\Laravel\ErrorsRegistrar implements PackageRegistrar
  register(Application $app): void  // L23
```

### ProblemDefinitions

`Errors/Laravel/ProblemDefinitions.php:21` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Errors\Laravel\ProblemDefinitions
  static register(Application $app, string $composerManifest, string $provider): void  // L30
```

### ProblemRegistryFactory

`Errors/Laravel/ProblemRegistryFactory.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Errors\Laravel\ProblemRegistryFactory
  make(Application $app): ProblemRegistry  // L22
```

## Events

### DomainEvent

`Events/DomainEvent.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
class Packman\Events\DomainEvent
  __construct(public ?ContextScopeInterface $scope = null, ?string $scopeId = null, ?DateTimeImmutable $occurredAt = null, ?string $eventId = null)  // L25
  static name(): string  // L37
```

## Extensions

### ContributesToSlots

`Extensions/Concerns/Composition/ContributesToSlots.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Composition\ContributesToSlots
  definedSlots(): array  // L18
  slotContributions(): array  // L24
```

### ProvidesCapabilities

`Extensions/Concerns/Composition/ProvidesCapabilities.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Composition\ProvidesCapabilities
  definedCapabilities(): array  // L18
  providedCapabilities(): array  // L24
```

### ProvidesPanels

`Extensions/Concerns/Composition/ProvidesPanels.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Composition\ProvidesPanels
  panelProviders(): array  // L18
```

### Configurable

`Extensions/Concerns/Configuration/Configurable.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Configuration\Configurable
  defaultConfigPath(): ?string  // L19
  optionsClass(): ?string  // L25
  configSectionClass(): ?string  // L31
```

### InteractsWithDatabaseSettings

`Extensions/Concerns/Configuration/InteractsWithDatabaseSettings.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Configuration\InteractsWithDatabaseSettings
  defaultSettings(): array  // L18
  sensitiveSettings(): array  // L24
```

### OwnsSchema

`Extensions/Concerns/Persistence/OwnsSchema.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Persistence\OwnsSchema
  tablePrefix(): ?string  // L17
  tableNouns(): array  // L23
  migrationPath(): ?string  // L28
  schemaSetProviders(): array  // L34
  schemaComponents(): array  // L40
```

### RegistersInDatabase

`Extensions/Concerns/Persistence/RegistersInDatabase.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Persistence\RegistersInDatabase
  persistsStateInDatabase(): bool  // L17
  tracksOwnedRecords(): bool  // L22
  defaultEdition(): string  // L27
```

### DeclaresFeatureFlags

`Extensions/Concerns/Runtime/DeclaresFeatureFlags.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Runtime\DeclaresFeatureFlags
  featureFlags(): array  // L19
```

### HasLifecycleHooks

`Extensions/Concerns/Runtime/HasLifecycleHooks.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Runtime\HasLifecycleHooks
  onEnableHook(): ?string  // L18
  onDisableHook(): ?string  // L24
  onPurgeHook(): ?string  // L30
  onUpgradeHook(): ?string  // L36
  removalGuard(): ?string  // L42
```

### ProvidesDiagnostics

`Extensions/Concerns/Runtime/ProvidesDiagnostics.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
trait Packman\Extensions\Concerns\Runtime\ProvidesDiagnostics
  healthChecks(): array  // L18
  problemProviders(): array  // L24
```

### WithCapabilities

`Extensions/Contracts/Composition/WithCapabilities.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Composition\WithCapabilities
  definedCapabilities(): array  // L14
  providedCapabilities(): array  // L17
```

### WithPanels

`Extensions/Contracts/Composition/WithPanels.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Composition\WithPanels
  panelProviders(): array  // L14
```

### WithSlots

`Extensions/Contracts/Composition/WithSlots.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Composition\WithSlots
  definedSlots(): array  // L14
  slotContributions(): array  // L17
```

### WithConfiguration

`Extensions/Contracts/Configuration/WithConfiguration.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Configuration\WithConfiguration
  configRoot(): string  // L15
  defaultConfigPath(): ?string  // L17
  optionsClass(): ?string  // L20
  configSectionClass(): ?string  // L23
```

### WithDatabaseSettings

`Extensions/Contracts/Configuration/WithDatabaseSettings.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Configuration\WithDatabaseSettings
  settingsNamespace(): string  // L13
  defaultSettings(): array  // L16
  sensitiveSettings(): array  // L19
```

### WithDatabaseRegistration

`Extensions/Contracts/Persistence/WithDatabaseRegistration.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Persistence\WithDatabaseRegistration
  persistsStateInDatabase(): bool  // L13
  tracksOwnedRecords(): bool  // L15
  defaultEdition(): string  // L17
```

### WithSchema

`Extensions/Contracts/Persistence/WithSchema.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Persistence\WithSchema
  tablePrefix(): ?string  // L13
  tableNouns(): array  // L16
  migrationPath(): ?string  // L18
  schemaSetProviders(): array  // L21
  schemaComponents(): array  // L24
```

### WithDiagnostics

`Extensions/Contracts/Runtime/WithDiagnostics.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Runtime\WithDiagnostics
  healthChecks(): array  // L14
  problemProviders(): array  // L17
```

### WithFeatureFlags

`Extensions/Contracts/Runtime/WithFeatureFlags.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Runtime\WithFeatureFlags
  featureFlags(): array  // L15
```

### WithLifecycleHooks

`Extensions/Contracts/Runtime/WithLifecycleHooks.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Runtime\WithLifecycleHooks
  onEnableHook(): ?string  // L14
  onDisableHook(): ?string  // L17
  onPurgeHook(): ?string  // L20
  removalGuard(): ?string  // L23
```

### WithUpgradeHook

`Extensions/Contracts/Runtime/WithUpgradeHook.php:11` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Extensions\Contracts\Runtime\WithUpgradeHook
  onUpgradeHook(): ?string  // L14
```

### ExtensionFacetRegistrar

`Extensions/Laravel/ExtensionFacetRegistrar.php:31` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Extensions\Laravel\ExtensionFacetRegistrar
  static register(Application $app, object|string $extension, ?string $composerManifest = null): ExtensionFacetProfile  // L37
  static registerConfiguration(Application $app, string $configRoot, ?string $defaultConfigPath, ?string $optionsClass, ?string $configSectionClass = null): void  // L65
  static registerDiagnostics(Application $app, array $healthChecks, array $problemProviders = [], ?string $composerManifest = null): void  // L155
  static discoverComposerManifest(string $extensionClass): ?string  // L187
```

## Features

### FeatureFlagsInterface

`Features/Contracts/FeatureFlagsInterface.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Features\Contracts\FeatureFlagsInterface
  define(FeatureFlagDefinition $def): void  // L18
```

## Foundation

### ApplicationLocator

`Foundation/ApplicationLocator.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Foundation\ApplicationLocator
  static current(): Application  // L21
```

### RegistersNothingOnBoot

`Foundation/Concerns/RegistersNothingOnBoot.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
trait Packman\Foundation\Concerns\RegistersNothingOnBoot
  boot(Application $app): void  // L16
```

### RegistersPackageRegistrars

`Foundation/Concerns/RegistersPackageRegistrars.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
trait Packman\Foundation\Concerns\RegistersPackageRegistrars
  register(): void  // L19
  boot(): void  // L24
```

### PackageRegistrar

`Foundation/Contracts/PackageRegistrar.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Foundation\Contracts\PackageRegistrar
  register(Application $app): void  // L14
  boot(Application $app): void  // L16
```

## Пакет

### PackmanServiceProvider

`PackmanServiceProvider.php:28` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\PackmanServiceProvider extends ServiceProvider
  register(): void  // L40
  boot(): void  // L55
```

## Settings

### SettingDefaultsProviderInterface

`Settings/Contracts/SettingDefaultsProviderInterface.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Settings\Contracts\SettingDefaultsProviderInterface
  defaultFor(string $namespace, string $key): mixed  // L16
  isSensitive(string $namespace, string $key): bool  // L18
```
