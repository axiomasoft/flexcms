# axiomasoft/vaulter-core · исходные типы и методы

`vaulter@c773cd10b03888b5bfb1a1b7dca3353f79e9dab7` · `packages/core/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Configuration

### CompiledOptionsCache

`Configuration/CompiledOptionsCache.php:19` · `SpiKind::Call, since: '1.0'`

```php
class Vaulter\Configuration\CompiledOptionsCache
  static resolve(Container $app, string $configKey, Closure $compile): object  // L30
```

## Contracts

### IdStrategy

`Contracts/IdStrategy.php:21` · `SpiKind::Implement`

```php
interface Vaulter\Contracts\IdStrategy
  key(Blueprint $table, string $column = 'id'): void  // L26
  reference(Blueprint $table, string $column, bool $nullable = false): void  // L32
  actor(Blueprint $table, string $column, bool $nullable = false): void  // L38
  cast(): string  // L43
  modelConcern(): ?string  // L50
  newId(): string|int|null  // L56
```

### MetricsRecorder

`Contracts/Observability/MetricsRecorder.php:16` · `SpiKind::Implement`

```php
interface Vaulter\Contracts\Observability\MetricsRecorder
  counter(string $name, int|float $amount = 1, array $labels = []): void  // L21
  gauge(string $name, int|float $value, array $labels = []): void  // L26
  histogram(string $name, int|float $value, array $labels = []): void  // L31
  timing(string $name, callable $operation, array $labels = []): mixed  // L40
```

### TraceRecorder

`Contracts/Observability/TraceRecorder.php:16` · `SpiKind::Implement`

```php
interface Vaulter\Contracts\Observability\TraceRecorder
  span(string $name, callable $operation, array $attributes = []): mixed  // L25
```

### RouteLabelSource

`Contracts/Routing/RouteLabelSource.php:17` · `SpiKind::Implement`

```php
interface Vaulter\Contracts\Routing\RouteLabelSource
  operations(): array  // L20
  operationPaths(): array  // L28
  throttled(): array  // L31
```

### ProductionInvariant

`Contracts/Security/ProductionInvariant.php:16` · `SpiKind::Implement`

```php
interface Vaulter\Contracts\Security\ProductionInvariant
  id(): string  // L19
  violation(): ?string  // L22
```

### HostTenantResolver

`Contracts/Tenancy/HostTenantResolver.php:15` · `SpiKind::Implement`

```php
interface Vaulter\Contracts\Tenancy\HostTenantResolver extends TenantResolver
  current(): ?string  // L18
```

### ResolvesOwnerTenant

`Contracts/Tenancy/ResolvesOwnerTenant.php:12` · `SpiKind::Implement`

```php
interface Vaulter\Contracts\Tenancy\ResolvesOwnerTenant
  tenantOf(Model $owner): int|string|null  // L14
```

### TenantResolver

`Contracts/Tenancy/TenantResolver.php:11` · `SpiKind::Implement`

```php
interface Vaulter\Contracts\Tenancy\TenantResolver
  current(): int|string|null  // L13
```

## Пакет

### CoreModule

`CoreModule.php:85` · `проверить атрибуты в исходнике`

```php
class Vaulter\CoreModule implements ExtensionPlugin, WithCapabilities, WithConfiguration, WithDiagnostics, WithModuleRuntime, WithSchema, WithSlots
  manifest(): PluginManifest  // L114
  register(PluginRegistrar $registrar): void  // L124
  configRoot(): string  // L127
  defaultConfigPath(): string  // L133
  optionsClass(): string  // L139
  tablePrefix(): string  // L145
  tableNouns(): array  // L152
  migrationPath(): string  // L158
  schemaSetProviders(): array  // L165
  schemaComponents(): array  // L172
  definedSlots(): array  // L179
  slotContributions(): array  // L193
  healthChecks(): array  // L209
  problemProviders(): array  // L219
  static ownedSchema(): string  // L226
  moduleRuntime(): PluginModuleSpec  // L231
```

## Errors

### VaulterProblemDefinitions

`Errors/VaulterProblemDefinitions.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Vaulter\Errors\VaulterProblemDefinitions implements ProblemDefinitionProvider
  definitions(): iterable  // L24
```

## Events

### DescribesEvent

`Events/Concerns/DescribesEvent.php:22` · `SpiKind::Implement`

```php
trait Vaulter\Events\Concerns\DescribesEvent
  spec(): EventSpec  // L26
```

### EventSink

`Events/EventSink.php:23` · `SpiKind::Implement`

```php
interface Vaulter\Events\EventSink
  record(DomainEvent $event, SinkWriter $writer): SinkResult  // L25
```

### EventTypeContract

`Events/EventTypeContract.php:23` · `SpiKind::Implement`

```php
interface Vaulter\Events\EventTypeContract extends BackedEnum
  spec(): EventSpec  // L25
  label(): string  // L27
```

### ConsumeResult

`Events/Outbox/ConsumeResult.php:15` · `SpiKind::Call`

```php
class Vaulter\Events\Outbox\ConsumeResult
  static done(): self  // L28
  static retry(string $error): self  // L33
  static dead(string $error): self  // L38
```

### DeliveryControl

`Events/Outbox/DeliveryControl.php:25` · `SpiKind::Call`

```php
class Vaulter\Events\Outbox\DeliveryControl
  __construct(private readonly VaulterDatabase $database, private readonly DatabaseOptions $tables, public readonly string $eventId, public readonly string $consumerId, public readonly int $generation, private ?string $continuation)  // L27
  continuation(): ?string  // L37
  saveContinuation(string $cursor): bool  // L43
  isCurrent(): bool  // L54
```

### OutboxConsumer

`Events/Outbox/OutboxConsumer.php:22` · `SpiKind::Implement`

```php
interface Vaulter\Events\Outbox\OutboxConsumer
  id(): string  // L25
  deliveryClass(): DeliveryClass  // L28
  subscribes(EventTypeContract $type): bool  // L30
  consume(OutboxEnvelope $envelope, DeliveryControl $control): ConsumeResult  // L32
```

### OutboxEnvelope

`Events/Outbox/OutboxEnvelope.php:25` · `SpiKind::Call`

```php
class Vaulter\Events\Outbox\OutboxEnvelope
  __construct(public string $eventId, public int $outboxSeq, public string $type, public bool $external, public ?string $tenantId, public string $scopeKind, public ?string $scopeId, public ?string $aggregateType, public ?string $aggregateId, public ?int $sequence, public CarbonImmutable $createdAt, public array $payload)  // L42
  static body(DomainEvent $event, ?int $changeSeq = null): array  // L63
```

### SinkWriter

`Events/SinkWriter.php:20` · `SpiKind::Call`

```php
class Vaulter\Events\SinkWriter
  __construct(private readonly VaulterDatabase $database)  // L28
  connection(): Connection  // L30
  insertOnce(string $table, array $row, string $uniqueColumn): bool  // L44
  share(string $key, int|string|null $value): void  // L52
  shared(string $key): int|string|null  // L57
```

## Exceptions

### ProblemException

`Exceptions/Contracts/ProblemException.php:10` · `проверить атрибуты в исходнике`

```php
interface Vaulter\Exceptions\Contracts\ProblemException
  problemCode(): string  // L12
  httpStatus(): int  // L14
  problemDetails(): array  // L23
```

## Http

### ProblemCodeSource

`Http/Problems/ProblemCodeSource.php:16` · `SpiKind::Implement`

```php
interface Vaulter\Http\Problems\ProblemCodeSource
  translationNamespace(): string  // L19
  codes(): array  // L24
```

## Idempotency

### ReceiptCodec

`Idempotency/ReceiptCodec.php:17` · `SpiKind::Implement`

```php
interface Vaulter\Idempotency\ReceiptCodec
  kind(): string  // L20
  version(): int  // L23
  encode(mixed $result): array  // L28
  decode(array $body, int $version): mixed  // L35
  resource(mixed $result): ?ResourceRef  // L38
```

### ReplayAuthorizer

`Idempotency/ReplayAuthorizer.php:17` · `SpiKind::Implement`

```php
interface Vaulter\Idempotency\ReplayAuthorizer
  scope(mixed $result): ?ResourceRef  // L23
  authorize(?ResourceRef $resource, ?ResourceRef $scope): void  // L30
```

## Laravel

### VaulterPluginRegistrar

`Laravel/VaulterPluginRegistrar.php:16` · `SpiKind::Call, since: '1.0'`

```php
class Vaulter\Laravel\VaulterPluginRegistrar
  static register(Application $app, string $plugin, ?string $composerManifest = null): void  // L19
```

## Modules

### CapabilityProvider

`Modules/CapabilityProvider.php:14` · `проверить атрибуты в исходнике`

```php
class Vaulter\Modules\CapabilityProvider
  __construct(public string $contract, public string $module, public ?string $implementation = null, public ?string $configKey = null, public ?string $default = null)  // L21
  fromConfig(): bool  // L29
```

### GuardsRemoval

`Modules/GuardsRemoval.php:17` · `SpiKind::Implement`

```php
interface Vaulter\Modules\GuardsRemoval
  static removalGuard(): string  // L20
```

### ModuleBindings

`Modules/ModuleBindings.php:18` · `SpiKind::Implement`

```php
interface Vaulter\Modules\ModuleBindings
  register(Application $app): void  // L20
  boot(Application $app): void  // L22
```

### ModuleReferences

`Modules/ModuleReferences.php:21` · `SpiKind::Implement, since: '1.0'`

```php
interface Vaulter\Modules\ModuleReferences
  keptBy(string $module): array  // L28
  keptOn(string $module): array  // L35
  releaseKeptBy(string $module): int  // L43
```

### ModuleSchedule

`Modules/ModuleSchedule.php:17` · `SpiKind::Implement`

```php
interface Vaulter\Modules\ModuleSchedule
  define(Schedule $schedule, Repository $config): void  // L19
```

### OwnsSchema

`Modules/OwnsSchema.php:16` · `SpiKind::Implement`

```php
interface Vaulter\Modules\OwnsSchema
  static ownedSchema(): string  // L19
```

### RemovalGuard

`Modules/RemovalGuard.php:20` · `SpiKind::Implement`

```php
interface Vaulter\Modules\RemovalGuard
  blockers(string $module): array  // L27
```

### WithModuleRuntime

`Modules/WithModuleRuntime.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Vaulter\Modules\WithModuleRuntime
  moduleRuntime(): PluginModuleSpec  // L14
```

## Operations

### OperationMiddleware

`Operations/OperationMiddleware.php:18` · `SpiKind::Implement`

```php
interface Vaulter\Operations\OperationMiddleware
  handle(Operation $operation, Closure $next): mixed  // L21
```

### OperationPolicySource

`Operations/OperationPolicySource.php:17` · `SpiKind::Implement`

```php
interface Vaulter\Operations\OperationPolicySource
  policies(): array  // L22
```

## Providers

### BindingsRegistrar

`Providers/BindingsRegistrar.php:60` · `проверить атрибуты в исходнике`

```php
class Vaulter\Providers\BindingsRegistrar implements ModuleBindings
  register(Application $app): void  // L65
  boot(Application $app): void  // L233
```

### CoreKernelRegistrar

`Providers/CoreKernelRegistrar.php:46` · `kind: SpiKind::Call, since: '1.0'`

```php
class Vaulter\Providers\CoreKernelRegistrar implements PackageRegistrar
  register(Application $app): void  // L49
  boot(Application $app): void  // L118
  bootWithPublisher(Application $app, Closure $publishes): void  // L121
```

### EventsRegistrar

`Providers/EventsRegistrar.php:16` · `проверить атрибуты в исходнике`

```php
class Vaulter\Providers\EventsRegistrar implements ModuleBindings
  register(Application $app): void  // L18
  boot(Application $app): void  // L33
```

### HttpRegistrar

`Providers/HttpRegistrar.php:32` · `проверить атрибуты в исходнике`

```php
class Vaulter\Providers\HttpRegistrar
  register(Application $app): void  // L34
  boot(Application $app): void  // L51
```

### SchedulingRegistrar

`Providers/SchedulingRegistrar.php:23` · `SpiKind::Call`

```php
class Vaulter\Providers\SchedulingRegistrar
  static task(Schedule $schedule, string $command, ScheduleFrequency $frequency, int $expiry, array $arguments = []): Event  // L31
  static whenScheduling(Application $app, Closure $callback): void  // L44
```

## Schema

### CoreSchemaSets

`Schema/CoreSchemaSets.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Vaulter\Schema\CoreSchemaSets implements SchemaSetProvider
  sets(): array  // L22
```

### ModuleSchema

`Schema/ModuleSchema.php:16` · `SpiKind::Implement`

```php
interface Vaulter\Schema\ModuleSchema
  entities(): array  // L19
  keyColumns(): array  // L22
  create(string $entity): void  // L24
  drop(string $entity): void  // L26
```

### SchemaHelpers

`Schema/SchemaHelpers.php:26` · `SpiKind::Call`

```php
class Vaulter\Schema\SchemaHelpers
  __construct(private readonly DatabaseOptions $config, private readonly IdStrategyResolver $resolver)  // L29
  schemaConnection(): Builder  // L39
  dbConnection(): Connection  // L49
  ids(): IdStrategy  // L54
  table(string $entity): string  // L59
  panelDiscriminator(Blueprint $table): void  // L68
  tenant(Blueprint $table): void  // L76
  ipColumn(Blueprint $table): void  // L86
  binaryColumn(Blueprint $table, string $column): void  // L102
  counterColumn(Blueprint $table, string $column): void  // L120
  nameKeyColumn(Blueprint $table): void  // L127
  addHeadForeignKey(string $aggregate, string $revisions, string $owner): void  // L142
  dropHeadForeignKey(string $aggregate): void  // L167
  foreignKeyIndex(Blueprint $table, string $column): void  // L183
  hasForeignKey(string $table, string $name): bool  // L190
  assertEnforcedMysqlChecks(): void  // L206
```

### VaulterMigration

`Schema/VaulterMigration.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
class Vaulter\Schema\VaulterMigration extends PackmanMigration
  getConnection(): ?string  // L21
```

## Support

### LoadTier

`Support/LoadTier.php:18` · `SpiKind::Call`

```php
class Vaulter\Support\LoadTier
  static label(): string  // L26
  static set(?string $tier): void  // L34
```

## Tenancy

### RestoreTenantContext

`Tenancy/RestoreTenantContext.php:25` · `проверить атрибуты в исходнике`

```php
class Vaulter\Tenancy\RestoreTenantContext
  __construct(private ?Container $container = null)  // L29
  static current(): ?string  // L31
  handle(mixed $passable, Closure $next): mixed  // L48
  run(string $tenantId, Closure $work): mixed  // L99
  hostResolver(): ?HostTenantResolver  // L109
  matches(string $tenantId): bool  // L133
```

## Testing

### ModuleContractTests

`Testing/Contracts/ModuleContractTests.php:42` · `проверить атрибуты в исходнике`

```php
class Vaulter\Testing\Contracts\ModuleContractTests
  assertModuleContract(ExtensionPlugin $module, array $requires = []): void  // L47
```

## Пакет

### VaulterServiceProvider

`VaulterServiceProvider.php:19` · `проверить атрибуты в исходнике`

```php
class Vaulter\VaulterServiceProvider extends ServiceProvider
  register(): void  // L33
  boot(): void  // L43
```
