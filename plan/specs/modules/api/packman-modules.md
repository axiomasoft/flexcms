# axiomasoft/packman-modules · исходные типы и методы

`packman@87c028a1e462b9c2aa41159a119f53264547c950` · `packages/modules/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Contracts

### FieldCastRegistry

`Contracts/Compiler/FieldCastRegistry.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Compiler\FieldCastRegistry
  register(string $castClass, string $type): void  // L18
  typeFor(string $cast): ?string  // L21
```

### ManifestSectionCompiler

`Contracts/Compiler/ManifestSectionCompiler.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Compiler\ManifestSectionCompiler
  mode(): string  // L17
  phase(): int  // L19
  compile(array $declarations, array $all): void  // L25
  normalize(ModuleManifest $manifest, Api $api, string $ownerVersion): array  // L28
```

### ModuleCompilation

`Contracts/Compiler/ModuleCompilation.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Compiler\ModuleCompilation
  compile(array $manifests, ?array $installedPackages = null, ?callable $onStage = null, ?array $installedVersions = null): CompiledRegistry  // L33
```

### ModuleDefinition

`Contracts/Definition/ModuleDefinition.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
class Packman\Modules\Contracts\Definition\ModuleDefinition
  manifest(): ModuleManifest  // L19
```

### ModuleDiscovery

`Contracts/Definition/ModuleDiscovery.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Definition\ModuleDiscovery
  discover(): array  // L31
```

### ModuleRegistrar

`Contracts/Definition/ModuleRegistrar.php:27` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Definition\ModuleRegistrar
  register(string ...$providers): void  // L30
  registered(): array  // L33
```

### EntityRegistry

`Contracts/Entities/EntityRegistry.php:20` · `проверить атрибуты в исходнике`

```php
interface Packman\Modules\Contracts\Entities\EntityRegistry
  get(string $handle): EntityDefinition  // L23
  has(string $handle): bool  // L25
  all(?ContextScopeInterface $ctx = null): array  // L28
  byCapability(Capability $cap, ?ContextScopeInterface $ctx = null): array  // L31
  forModel(string $modelClass): ?EntityDefinition  // L34
```

### EntityRegistryHook

`Contracts/Entities/EntityRegistryHook.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Entities\EntityRegistryHook
  wire(EntityRegistry $registry): void  // L16
```

### DisableHook

`Contracts/Lifecycle/DisableHook.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Lifecycle\DisableHook
  __invoke(ModuleRuntimeContext $ctx): void  // L18
```

### EnableHook

`Contracts/Lifecycle/EnableHook.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Lifecycle\EnableHook
  __invoke(ModuleRuntimeContext $ctx): void  // L18
```

### ModuleActivationGate

`Contracts/Lifecycle/ModuleActivationGate.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Lifecycle\ModuleActivationGate
  check(ContextScopeInterface $ctx, string $module, string $edition): ModuleActivationDecision  // L20
```

### ModuleLifecycle

`Contracts/Lifecycle/ModuleLifecycle.php:24` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Lifecycle\ModuleLifecycle
  enable(string $module, string $edition = 'standard', bool $cascade = false): void  // L35
  disable(string $module, DisableReason $reason, bool $cascade = false): void  // L42
  uninstall(string $module, bool $keepData = true): void  // L49
  upgrade(string $module): void  // L55
  repair(string $module): void  // L64
  status(string $module): ModuleStatus  // L66
```

### PurgeHook

`Contracts/Lifecycle/PurgeHook.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Lifecycle\PurgeHook
  __invoke(ModuleRuntimeContext $ctx): void  // L18
```

### RecordsRegistrar

`Contracts/Lifecycle/RecordsRegistrar.php:20` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Lifecycle\RecordsRegistrar
  claim(string $module, string $recordType, string $reference, array $meta = []): void  // L23
  release(string $module, string $recordType, string $reference): void  // L25
```

### UpgradeHook

`Contracts/Lifecycle/UpgradeHook.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Lifecycle\UpgradeHook
  __invoke(ModuleRuntimeContext $ctx): void  // L18
```

### ModuleRegistry

`Contracts/Registry/ModuleRegistry.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
interface Packman\Modules\Contracts\Registry\ModuleRegistry
  all(): array  // L23
  get(string $name): CompiledModule  // L26
  active(ContextScopeInterface $ctx): array  // L29
  isActive(string $name, ContextScopeInterface $ctx): bool  // L31
  compiled(): CompiledRegistry  // L42
```

### ModuleRegistryCache

`Contracts/Registry/ModuleRegistryCache.php:26` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Registry\ModuleRegistryCache
  rememberEnabled(string $accountId, int $version, Closure $resolver): array  // L32
```

### ModuleStateReader

`Contracts/Registry/ModuleStateReader.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface Packman\Modules\Contracts\Registry\ModuleStateReader
  enabledFor(ContextScopeInterface $ctx): array  // L20
```

### RegistryIntrospection

`Contracts/Registry/RegistryIntrospection.php:17` · `проверить атрибуты в исходнике`

```php
interface Packman\Modules\Contracts\Registry\RegistryIntrospection
  extensionPoints(): RegistryMap  // L19
  why(string $module, ?ContextScopeInterface $context): ModuleExplanation  // L21
```

### VersionedModuleStateReader

`Contracts/Registry/VersionedModuleStateReader.php:13` · `kind: SpiKind::Implement, since: '0.1.1'`

```php
interface Packman\Modules\Contracts\Registry\VersionedModuleStateReader extends ModuleStateReader
  versionFor(ContextScopeInterface $ctx): int  // L15
```

## Data

### CompiledEntityField

`Data/Compiler/CompiledEntityField.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Compiler\CompiledEntityField
  __construct(public EntityField $extender, public string $declaringModule, public bool $sleeping)  // L21
  toArray(): array  // L34
  static fromArray(array $data): self  // L46
```

### CompiledModule

`Data/Compiler/CompiledModule.php:26` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Compiler\CompiledModule
  __construct(public string $composerName, public ?string $title, public ?string $tablePrefix, public array $requires, public array $editions, public array $components, public ?string $onEnableHook = null, public ?string $onDisableHook = null, public ?string $onPurgeHook = null, public ?string $onUpgradeHook = null)  // L37
  static fromManifest(ModuleManifest $manifest): self  // L50
  static fromArray(array $data): self  // L70
  toArray(): array  // L122
```

### CompiledRegistry

`Data/Compiler/CompiledRegistry.php:34` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Compiler\CompiledRegistry
  __construct(public array $entities, public array $entityFields, public array $permissions, public array $api, public array $filament, public array $menu, public array $routes, public array $workflow, public array $settings = [], public array $featureFlags = [], public array $listeners = [], string $fingerprint = '', public array $compiler = [], public array $modules = [], public array $extensions = [], public array $replacements = [])  // L63
  static empty(): self  // L94
  toArray(): array  // L120
  static fromArray(array $data): self  // L146
  static hashCanonical(array $compiler, array $modules, array $extensions, array $replacements): string  // L306
  static extenderToArray(Extender $extender): array  // L352
  static extenderFromArray(string $class, array $data): Extender  // L374
```

### InstalledPackageVersion

`Data/Compiler/InstalledPackageVersion.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Compiler\InstalledPackageVersion
  __construct(public string $name, public string $version, public ?string $reference)  // L18
  canonical(): array  // L25
```

### NormalizedExtension

`Data/Compiler/NormalizedExtension.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Compiler\NormalizedExtension
  __construct(public string $point, public string $id, public string $owner, public string $ownerVersion, public array $payload, public ?string $after = null)  // L17
  key(): string  // L26
  canonical(): array  // L32
```

### Entity

`Data/Entities/Entity.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Entities\Entity implements Extender
  static make(string $model): self  // L53
  handle(string $handle): self  // L58
  table(string $table): self  // L65
  label(string $singular, string $plural): self  // L72
  titleAttribute(string $attr): self  // L80
  capabilities(Capability ...$capabilities): self  // L87
  searchable(): self  // L96
  auditable(): self  // L103
  customFields(): self  // L110
  workflowable(): self  // L117
  commentable(): self  // L124
  documentable(): self  // L131
  fields(array $fields): self  // L139
```

### EntityDefinition

`Data/Entities/EntityDefinition.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Entities\EntityDefinition
  __construct(public string $handle, public string $model, public string $table, public string $module, public string $labelSingular, public string $labelPlural, public array $capabilities, public array $fields, public ?string $titleAttribute)  // L24
  toArray(): array  // L44
  static fromArray(array $data): self  // L62
```

### EntityField

`Data/Entities/EntityField.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Entities\EntityField implements Extender
  static scalar(string $entityHandle, string $fieldHandle, string $type, array $meta = []): self  // L50
  static relation(string $entityHandle, string $fieldHandle, string $relationType, string $related): self  // L63
  required(): self  // L75
  searchable(): self  // L82
```

### FieldDefinition

`Data/Entities/FieldDefinition.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Entities\FieldDefinition
  __construct(public string $handle, public string $type, public bool $required = false, public bool $searchable = false, public ?JsonDocument $meta = null)  // L22
  toArray(): array  // L37
  static fromArray(array $data): self  // L51
```

### Api

`Data/Extenders/Api.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Extenders\Api implements Extender
  static entity(string $entityHandle): self  // L126
  static operation(string $id, string $method, string $path, string $handler, string $ability, array $requestSchema, array $responseSchema, array $rules = [], string $version = 'v1', int $successStatus = 200): self  // L141
  static extendResource(string $entityHandle): self  // L169
  readonly(): self  // L178
  fields(array $read = [], ?array $write = null): self  // L193
  asQuery(): self  // L208
  asCommand(): self  // L213
  asAsyncCommand(): self  // L218
  asBulkQuery(): self  // L225
  asBulkCommand(): self  // L233
  requiresScopes(string ...$scopes): self  // L241
  idempotency(string $requirement): self  // L248
  paginate(array $pagination): self  // L257
  capability(string ...$capabilities): self  // L264
  deprecated(string $id, string $deprecatedAt, ?string $sunsetAt, ?string $successor, string $migrationUri): self  // L271
  effect(string $mode): self  // L289
  include(string ...$relations): self  // L304
  attribute(string $name, string $resolverClass): self  // L312
  static tool(string $code, string $handler, string $ability, array $inputSchema, array $outputSchema, string $sideEffect, string $idempotency, string $toolVersion = 'v1', array $availability = []): self  // L325
  static exposeTool(string $operationId, string $operationVersion, string $code, string $toolVersion, string $sideEffect, string $idempotency, array $argumentSchema, array $resultSchema, array $parameterMap = []): self  // L357
  titled(string $title, string $description = ''): self  // L383
  cost(array $recipe): self  // L394
```

### Permissions

`Data/Extenders/Permissions.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Extenders\Permissions implements Extender
  static group(string $entity, array $actions, string $panel = 'app'): self  // L25
  scopeable(): self  // L30
```

### ModuleActivationDecision

`Data/Lifecycle/ModuleActivationDecision.php:16` · `проверить атрибуты в исходнике`

```php
class Packman\Modules\Data\Lifecycle\ModuleActivationDecision
  static allow(): self  // L24
  static deny(string $reason, ?string $upgradeHint = null): self  // L29
```

### ModuleManifest

`Data/Lifecycle/ModuleManifest.php:23` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Data\Lifecycle\ModuleManifest
  static make(string $composerName): self  // L100
  title(string $title): self  // L105
  description(string $text): self  // L116
  tablePrefix(string $prefix): self  // L123
  settingsNamespace(string $namespace): self  // L134
  requires(array $deps): self  // L146
  suggests(array $deps): self  // L154
  editions(array $map): self  // L162
  components(array $components): self  // L170
  settings(array $defaults): self  // L178
  panelProviders(array $providers): self  // L186
  extends(array $extenders): self  // L194
  featureFlags(array $flags): self  // L202
  listens(array $listeners): self  // L210
  onEnable(string $hookClass): self  // L218
  onDisable(string $hookClass): self  // L226
  onPurge(string $hookClass): self  // L234
  onUpgrade(string $hookClass): self  // L242
  replace(string $point, string $targetId, string $replacementId): self  // L249
```

### ModuleStatus

`Data/Lifecycle/ModuleStatus.php:18` · `проверить атрибуты в исходнике`

```php
class Packman\Modules\Data\Lifecycle\ModuleStatus
  __construct(public string $name, public ModuleState $state, public string $codeVersion, public ?string $dbVersion, public bool $pendingUpgrade, public string $edition)  // L20
```

## Events

### ModuleArchived

`Events/Lifecycle/ModuleArchived.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Events\Lifecycle\ModuleArchived extends DomainEvent
  __construct(public string $module)  // L18
  static name(): string  // L24
```

### ModuleDisabled

`Events/Lifecycle/ModuleDisabled.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Events\Lifecycle\ModuleDisabled extends DomainEvent
  __construct(public string $module, public DisableReason $reason)  // L20
  static name(): string  // L28
```

### ModuleEnabled

`Events/Lifecycle/ModuleEnabled.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Events\Lifecycle\ModuleEnabled extends DomainEvent
  __construct(public string $module, public string $edition, public array $migrationsRun)  // L21
  static name(): string  // L30
```

### ModulePurged

`Events/Lifecycle/ModulePurged.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Events\Lifecycle\ModulePurged extends DomainEvent
  __construct(public string $module, public array $droppedTables)  // L19
  static name(): string  // L27
```

### ModuleUpgraded

`Events/Lifecycle/ModuleUpgraded.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Events\Lifecycle\ModuleUpgraded extends DomainEvent
  __construct(public string $module, public string $fromVersion, public string $toVersion, public array $migrationsRun)  // L19
  static name(): string  // L29
```

## Internal

### DatabaseRecordsRegistrar

`Internal/Lifecycle/DatabaseRecordsRegistrar.php:20` · `проверить атрибуты в исходнике`

```php
class Packman\Modules\Internal\Lifecycle\DatabaseRecordsRegistrar implements RecordsRegistrar
  __construct(private ConnectionResolverInterface $connections, private ClockInterface $clock, private ?string $connection = null, private string $recordsTable = 'mod_records')  // L22
  claim(string $module, string $recordType, string $reference, array $meta = []): void  // L30
  release(string $module, string $recordType, string $reference): void  // L55
```

### ServiceProviderModuleRegistrar

`Internal/Registration/ServiceProviderModuleRegistrar.php:18` · `проверить атрибуты в исходнике`

```php
class Packman\Modules\Internal\Registration\ServiceProviderModuleRegistrar implements ModuleRegistrar
  __construct(private readonly Closure $application)  // L24
  register(string ...$providers): void  // L28
  registered(): array  // L36
```

### CompiledSettingDefaultsProvider

`Internal/Settings/CompiledSettingDefaultsProvider.php:22` · `проверить атрибуты в исходнике`

```php
class Packman\Modules\Internal\Settings\CompiledSettingDefaultsProvider implements SettingDefaultsProviderInterface
  __construct(private readonly ModuleRegistry $registry)  // L27
  defaultFor(string $namespace, string $key): mixed  // L30
  isSensitive(string $namespace, string $key): bool  // L36
```

## Laravel

### LifecycleRegistrar

`Laravel/LifecycleRegistrar.php:37` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Laravel\LifecycleRegistrar implements PackageRegistrar
  register(Application $app): void  // L42
```

### ModulesBootRegistrar

`Laravel/ModulesBootRegistrar.php:28` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Laravel\ModulesBootRegistrar implements PackageRegistrar
  register(Application $app): void  // L31
  boot(Application $app): void  // L34
```

### ModulesRegistrar

`Laravel/ModulesRegistrar.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Laravel\ModulesRegistrar implements PackageRegistrar
  register(Application $app): void  // L21
  boot(Application $app): void  // L27
```

### RegistryRegistrar

`Laravel/RegistryRegistrar.php:41` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Laravel\RegistryRegistrar implements PackageRegistrar
  register(Application $app): void  // L51
```

### SettingsRegistrar

`Laravel/SettingsRegistrar.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Laravel\SettingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L23
```

## Пакет

### ModulesServiceProvider

`ModulesServiceProvider.php:25` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\ModulesServiceProvider extends ServiceProvider
  register(): void  // L39
  boot(): void  // L53
```

## PHPStan

### NoDirectSystemTableWriteRule

`PHPStan/Rules/Boundaries/NoDirectSystemTableWriteRule.php:32` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\PHPStan\Rules\Boundaries\NoDirectSystemTableWriteRule implements Rule
  __construct(private array $systemTableNamespaces)  // L50
  getNodeType(): string  // L52
  processNode(Node $node, Scope $scope): array  // L61
```

### NoForeignPrefixSqlRule

`PHPStan/Rules/Boundaries/NoForeignPrefixSqlRule.php:32` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\PHPStan\Rules\Boundaries\NoForeignPrefixSqlRule implements Rule
  __construct(private array $modulePrefixes)  // L46
  getNodeType(): string  // L48
  processNode(Node $node, Scope $scope): array  // L57
```

### NoFsOutsideModuleRule

`PHPStan/Rules/Boundaries/NoFsOutsideModuleRule.php:33` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\PHPStan\Rules\Boundaries\NoFsOutsideModuleRule implements Rule
  __construct(private array $moduleNamespaces)  // L43
  getNodeType(): string  // L45
  processNode(Node $node, Scope $scope): array  // L54
```

### AbstractDatabaseCallRule

`PHPStan/Rules/Pooling/AbstractDatabaseCallRule.php:28` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\PHPStan\Rules\Pooling\AbstractDatabaseCallRule implements Rule
  getNodeType(): string  // L30
  processNode(Node $node, Scope $scope): array  // L39
```

### NoEvalRule

`PHPStan/Rules/Pooling/NoEvalRule.php:23` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\PHPStan\Rules\Pooling\NoEvalRule implements Rule
  getNodeType(): string  // L25
  processNode(Node $node, Scope $scope): array  // L34
```

### DatabaseCall

`PHPStan/Rules/Support/DatabaseCall.php:21` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\PHPStan\Rules\Support\DatabaseCall
  static matches(CallLike $node): bool  // L32
  static isFacade(Name $class): bool  // L46
  static constantStringArguments(CallLike $node, Scope $scope): array  // L56
  static statements(string $sql): array  // L74
```

## Testing

### ArrayEntityRegistry

`Testing/ArrayEntityRegistry.php:22` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Testing\ArrayEntityRegistry implements EntityRegistry
  __construct(?Closure $moduleActive = null, private ?Closure $activeModules = null)  // L33
  register(EntityDefinition $definition): void  // L38
  freeze(): void  // L43
  get(string $handle): EntityDefinition  // L48
  has(string $handle): bool  // L53
  all(?ContextScopeInterface $ctx = null): array  // L58
  byCapability(Capability $cap, ?ContextScopeInterface $ctx = null): array  // L63
  forModel(string $modelClass): ?EntityDefinition  // L68
```

### ExtensionContract

`Testing/ExtensionContract.php:28` · `kind: SpiKind::Call, since: '1.0'`

```php
class Packman\Modules\Testing\ExtensionContract
  static verify(array $manifests, array $installedPackages = []): self  // L40
  static sameImplementation(ExtensionStamp $stored, ExtensionStamp $current): bool  // L184
  passed(): bool  // L191
  errors(): array  // L197
  summary(): string  // L202
```
