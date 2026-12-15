# axiomasoft/azguard · исходные типы и методы

`azguard@6afbf29735a2c423dd8a7d8617a47eca73460352` · `packages/core/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Пакет

### AzGuardServiceProvider

`AzGuardServiceProvider.php:21` · `проверить атрибуты в исходнике`

```php
class AzGuard\AzGuardServiceProvider extends ServiceProvider
  boot(): void  // L34
```

### AzGuardStorageRegistrar

`AzGuardStorageRegistrar.php:18` · `проверить атрибуты в исходнике`

```php
class AzGuard\AzGuardStorageRegistrar implements PackageRegistrar
  register(Application $app): void  // L22
```

## Catalog

### PermissionDefinition

`Catalog/PermissionDefinition.php:22` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Catalog\PermissionDefinition
  __construct(public string $local, public PermissionAuthority $authority, public ?string $label = null, public ?string $group = null, public ?string $description = null, public ?BackedEnum $case = null, public ?string $resourceModel = null)  // L31
  equals(self $other): bool  // L43
```

## Changes

### Change

`Changes/Change.php:37` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Changes\Change
  static grant(string $panel, AccessScope $scope, SubjectRef $subject, RoleKey|PermissionPattern $key, string $origin, ?ActorRef $actor, ?DateTimeImmutable $until = null, array $fields = []): self  // L129
  static revoke(string $panel, AccessScope $scope, SubjectRef $subject, RoleKey|PermissionPattern $key, string $origin, ?ActorRef $actor, ?string $grantId = null): self  // L138
  static update(GrantRecord $stored, ?ActorRef $actor, GrantDetails $details, ?string $expectedFingerprint): self  // L147
  static createPermission(string $panel, TenantRef $tenant, string $name, PermissionDetails $details, ?ActorRef $actor): self  // L154
  static updatePermission(string $panel, TenantRef $tenant, string $name, PermissionDetails $details, ?ActorRef $actor): self  // L161
  static deletePermission(string $panel, TenantRef $tenant, string $name, ?ActorRef $actor): self  // L168
  static expire(GrantRecord $stored, ?ActorRef $actor): self  // L175
  static migrate(GrantRecord $stored, RoleKey $to, ?ActorRef $actor): self  // L185
  static touchPanel(string $panel, string $reason, ?ActorRef $actor): self  // L193
  withUntil(?DateTimeImmutable $until): self  // L200
  withFields(array $fields): self  // L213
  cancel(string $reason): never  // L227
  context(): ChangeContext  // L238
  isRole(): bool  // L245
  isAction(): bool  // L251
  bind(object $frame): self  // L257
  finalized(): self  // L269
  isFinal(): bool  // L277
  belongsTo(object $frame): bool  // L284
  correlationId(): ?string  // L290
  removedGrantIds(): array  // L299
  occurredAt(): DateTimeImmutable  // L305
  sameIdentity(self $other): bool  // L311
  static assertFieldShape(array $fields): void  // L329
```

### ChangeContext

`Changes/ChangeContext.php:28` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Changes\ChangeContext
  __construct(public Panel $panel, public AccessScope $scope, public ?ActorRef $actor, public ?Model $actorModel, public ?SubjectRef $subject, public ?Model $user, public ?BaseRole $role, public ChangeType $operation, public AssignmentScopePhase $phase, public array $proposed, public DateTimeImmutable $now, public StateToken $state)  // L34
```

### ChangeRecord

`Changes/ChangeRecord.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Changes\ChangeRecord
  __construct(public Change $change, public ChangeEffect $effect, public AccessEvent $event)  // L23
```

## Configuration

### ConfigSections

`Configuration/ConfigSections.php:21` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Configuration\ConfigSections
  __construct(private readonly ?Application $app = null)  // L28
  own(string $root, Closure $validate): void  // L38
  peekOwned(): array  // L67
  owned(): array  // L76
```

## Context

### AssignmentScopeDescription

`Context/AssignmentScopeDescription.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Context\AssignmentScopeDescription
  __construct(public array $components = [], public ?string $label = null, public ?string $directory = null, public bool $tenantOwner = true, public bool $resolvesThroughQuery = false)  // L25
```

### AssignmentScopeRuntime

`Context/AssignmentScopeRuntime.php:28` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Context\AssignmentScopeRuntime
  __construct(public Panel $panel, public AccessScope $scope, public SubjectRef $subject, public ?Model $user, public ?BaseRole $role, public Grant|RoleContribution|null $grant, public ?ActorRef $actor, public ?Model $actorModel, public DateTimeImmutable $now, public AssignmentScopePhase $phase, public array $proposed = [])  // L30
```

## Contracts

### AfterHook

`Contracts/Authorization/AfterHook.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Authorization\AfterHook
  after(AccessRequest $request, EvaluationContext $context, Decision $decision): void  // L20
```

### BeforeHook

`Contracts/Authorization/BeforeHook.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Authorization\BeforeHook
  before(AccessRequest $request, EvaluationContext $context): BeforeResult  // L20
```

### EvaluationContext

`Contracts/Authorization/EvaluationContext.php:26` · `kind: SpiKind::Call, since: '1.0'`

```php
interface AzGuard\Contracts\Authorization\EvaluationContext
  panel(): Panel  // L28
  scope(): AccessScope  // L30
  scopes(): array  // L35
  resource(): ?object  // L37
  state(): CodeStateToken|StateToken  // L39
  now(): DateTimeImmutable  // L41
  subjectModel(): ?Model  // L43
  actor(): ActorRef  // L45
  actorModel(): ?Model  // L47
  role(): ?BaseRole  // L49
  grant(): Grant|RoleContribution|null  // L51
  matchingGrants(): array  // L63
```

### FiltersAccessQueries

`Contracts/Authorization/FiltersAccessQueries.php:26` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Authorization\FiltersAccessQueries
  predicate(AccessRequest $request, string $resourceType, EvaluationContext $context, Grant|RoleContribution|null $contribution = null): AccessPredicate  // L28
```

### GrantCondition

`Contracts/Authorization/GrantCondition.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Authorization\GrantCondition
  allows(Grant|RoleContribution $grant, AccessRequest $request, EvaluationContext $context): bool  // L19
```

### Restriction

`Contracts/Authorization/Restriction.php:22` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Authorization\Restriction
  key(): string  // L24
  appliesTo(AccessRequest $request, EvaluationContext $context): bool  // L26
  check(AccessRequest $request, EvaluationContext $context): RestrictionResult  // L28
  exemptsSuperAdmin(): bool  // L30
```

### CacheKeySaltProvider

`Contracts/CacheKeySaltProvider.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\CacheKeySaltProvider
  saltDimensions(EvaluationContext $context): array  // L20
```

### PermissionCatalog

`Contracts/Catalog/PermissionCatalog.php:20` · `проверить атрибуты в исходнике`

```php
interface AzGuard\Contracts\Catalog\PermissionCatalog
  panel(): string  // L25
  has(PermissionKey|string $permission): bool  // L27
  find(PermissionKey|string $permission): ?PermissionDefinition  // L29
  get(PermissionKey|string $permission): PermissionDefinition  // L34
  keyOf(UnitEnum $case): PermissionKey  // L41
  all(): array  // L46
```

### ChangeParticipant

`Contracts/Changes/ChangeParticipant.php:21` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Changes\ChangeParticipant
  tables(): array  // L28
  record(array $records, OwnedRowsWriter $rows): void  // L31
```

### ChangePipe

`Contracts/Changes/ChangePipe.php:20` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Changes\ChangePipe
  handle(Change $change, Closure $next): ChangeResult  // L23
```

### GrantManager

`Contracts/Changes/GrantManager.php:21` · `проверить атрибуты в исходнике`

```php
interface AzGuard\Contracts\Changes\GrantManager
  page(GrantFilter $filter): GrantPage  // L24
  find(string $id): ?GrantRecord  // L27
  update(string $id, GrantDetails $details, ?string $expectedFingerprint = null): ChangeResult  // L35
  revokeMany(array $ids): ChangeResult  // L45
```

### OwnedRowsWriter

`Contracts/Changes/OwnedRowsWriter.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
interface AzGuard\Contracts\Changes\OwnedRowsWriter
  storage(): StorageDescriptor  // L20
  insert(string $table, array $rows): void  // L30
```

### PermissionManager

`Contracts/Changes/PermissionManager.php:21` · `проверить атрибуты в исходнике`

```php
interface AzGuard\Contracts\Changes\PermissionManager
  all(): array  // L28
  create(string $name, ?string $label = null, ?string $group = null, array $fields = [], ?string $description = null): ChangeResult  // L39
  update(string $name, PermissionDetails $details): ChangeResult  // L46
  delete(string $name): ChangeResult  // L53
```

### DoctorCheck

`Contracts/Diagnostics/DoctorCheck.php:20` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Diagnostics\DoctorCheck
  key(): string  // L23
  run(DoctorContext $context): iterable  // L26
```

### NullCacheKeySaltProvider

`Contracts/NullCacheKeySaltProvider.php:14` · `проверить атрибуты в исходнике`

```php
class AzGuard\Contracts\NullCacheKeySaltProvider implements CacheKeySaltProvider
  saltDimensions(EvaluationContext $context): array  // L19
```

### PanelAccess

`Contracts/Panels/PanelAccess.php:45` · `проверить атрибуты в исходнике`

```php
interface AzGuard\Contracts\Panels\PanelAccess
  definition(): Panel  // L47
  inTenant(Model|TenantRef $tenant): self  // L54
  fromOrigin(string $origin): self  // L59
  scope(): AccessScope  // L66
  for(Model|Authenticatable|SubjectRef $subject): SubjectAccess  // L71
  roles(): RoleCatalog  // L74
  grants(): GrantManager  // L77
  permissions(): PermissionManager  // L80
  schema(): PanelSchema  // L83
  decide(AccessRequest $request): Decision  // L89
  decideMany(iterable $requests): DecisionSet  // L98
  explain(AccessRequest $request): Explanation  // L104
  catalog(): PermissionCatalog  // L106
  visibility(): Visibility  // L108
  directories(): PanelDirectories  // L113
  state(): StateToken  // L121
  touch(): StateToken  // L128
```

### PanelRegistry

`Contracts/Panels/PanelRegistry.php:26` · `проверить атрибуты в исходнике`

```php
interface AzGuard\Contracts\Panels\PanelRegistry
  get(string $id): Panel  // L32
  find(string $id): ?Panel  // L37
  all(): array  // L44
  forModel(string $modelClass): array  // L52
  defaultFor(string $modelClass): ?Panel  // L61
  register(string $providerClass): void  // L71
  replace(string $providerClass): void  // L85
  configure(string $id, Closure $callback): void  // L94
  configureAll(Closure $callback): void  // L103
  isFrozen(): bool  // L105
```

### Plugin

`Contracts/Plugins/Plugin.php:20` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Plugins\Plugin
  id(): string  // L26
  register(PanelBuilder $panel, PluginContext $context): void  // L32
```

### RoleCatalog

`Contracts/Roles/RoleCatalog.php:16` · `проверить атрибуты в исходнике`

```php
interface AzGuard\Contracts\Roles\RoleCatalog
  all(): array  // L23
  find(string $key): ?RoleSchema  // L31
```

### AssignmentScopeDefinition

`Contracts/Scopes/AssignmentScopeDefinition.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\AssignmentScopeDefinition
  type(): string  // L21
  model(): ?string  // L26
  resolve(AssignmentScopeRef $ref): ?ResolvedAssignmentScope  // L31
```

### AssignmentScopeDirectory

`Contracts/Scopes/AssignmentScopeDirectory.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\AssignmentScopeDirectory
  search(string $type, string $term, LookupContext $lookup, int $limit): array  // L22
  describe(AssignmentScopeRef $context, LookupContext $lookup): ?AssignmentScopeOption  // L24
```

### AssignmentScopeEvaluator

`Contracts/Scopes/AssignmentScopeEvaluator.php:19` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\AssignmentScopeEvaluator
  validate(AssignmentScopeDefinition $definition, ?AssignmentScopeDefinition $registered): void  // L26
  allows(AssignmentScopeRuntime $runtime, ResolvedAssignmentScope $resolved): bool  // L29
  allowsMany(array $checks): array  // L35
```

### AssignmentScopeResolver

`Contracts/Scopes/AssignmentScopeResolver.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\AssignmentScopeResolver
  resolve(Request $request): ?AssignmentScopeRef  // L18
```

### DescribesAssignmentScope

`Contracts/Scopes/DescribesAssignmentScope.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\DescribesAssignmentScope extends AssignmentScopeDefinition
  description(): AssignmentScopeDescription  // L20
```

### MapsAssignmentScope

`Contracts/Scopes/MapsAssignmentScope.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\MapsAssignmentScope
  azguardContextType(): string  // L17
  azguardContextRelation(): ?string  // L20
```

### ProvidesAccessScope

`Contracts/Scopes/ProvidesAccessScope.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\ProvidesAccessScope
  azguardScope(): AccessScope  // L17
```

### ProvidesAssignmentScope

`Contracts/Scopes/ProvidesAssignmentScope.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\ProvidesAssignmentScope
  azguardAssignmentScope(): ?AssignmentScopeRef  // L17
```

### QueryableAssignmentScopeDefinition

`Contracts/Scopes/QueryableAssignmentScopeDefinition.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\QueryableAssignmentScopeDefinition extends AssignmentScopeDefinition
  query(): Builder  // L24
  tenantOf(Model $record): TenantRef  // L29
```

### QueryableAssignmentScopeEvaluator

`Contracts/Scopes/QueryableAssignmentScopeEvaluator.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\QueryableAssignmentScopeEvaluator extends AssignmentScopeEvaluator
  eligibleContexts(AssignmentScopeRuntime $runtime, QueryableAssignmentScopeDefinition $definition, Builder $contexts): bool  // L27
```

### ResolvedAssignmentScope

`Contracts/Scopes/ResolvedAssignmentScope.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Contracts\Scopes\ResolvedAssignmentScope
  __construct(public AssignmentScopeRef $ref, public TenantRef $tenant, public ?Model $record = null)  // L19
```

### ResourceScopeResolver

`Contracts/Scopes/ResourceScopeResolver.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Scopes\ResourceScopeResolver
  resolve(object $resource, ?AccessScope $selected = null): AccessScope  // L17
```

### AssignmentScopeSelection

`Contracts/Sources/AssignmentScopeSelection.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Contracts\Sources\AssignmentScopeSelection
  static everywhere(array $contributions): self  // L26
  static inEveryContext(array $contributions): self  // L39
  static in(array $refs, array $contributions): self  // L55
  static nowhere(): self  // L79
  isEverywhere(): bool  // L84
  appliesInEveryContext(): bool  // L90
  refs(): array  // L96
  contributions(): array  // L102
```

### ChecksHealth

`Contracts/Sources/ChecksHealth.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\ChecksHealth extends Source
  doctorChecks(): array  // L18
```

### DescribesSchema

`Contracts/Sources/DescribesSchema.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\DescribesSchema extends Source
  describe(Panel $panel, ?TenantRef $tenant = null): SourceDescription  // L18
```

### DynamicRoleSource

`Contracts/Sources/DynamicRoleSource.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\DynamicRoleSource extends FiltersQueries, ProvidesGrants
  catalogRevision(EvaluationContext $context): int|string  // L17
```

### FencesReads

`Contracts/Sources/FencesReads.php:22` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\FencesReads extends Source
  state(Panel $panel, TenantRef $tenant): StateToken  // L24
```

### FiltersQueries

`Contracts/Sources/FiltersQueries.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\FiltersQueries extends Source
  contextsCovering(SubjectRef $subject, PermissionKey $key, string $contextType, EvaluationContext $context): ?AssignmentScopeSelection  // L19
```

### ProvidesGrants

`Contracts/Sources/ProvidesGrants.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\ProvidesGrants extends Source
  grants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable  // L24
  volatility(): Volatility  // L26
```

### ProvidesPermissions

`Contracts/Sources/ProvidesPermissions.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\ProvidesPermissions extends Source
  permissions(Panel $panel, ?TenantRef $tenant = null): iterable  // L24
  isDynamic(): bool  // L30
```

### ProvidesPolicies

`Contracts/Sources/ProvidesPolicies.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\ProvidesPolicies extends Source
  policies(Panel $panel): iterable  // L23
```

### ProvidesRoleGrants

`Contracts/Sources/ProvidesRoleGrants.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\ProvidesRoleGrants extends Source
  roleGrants(SubjectRef $subject, array $scopes, EvaluationContext $context): iterable  // L24
  volatility(): Volatility  // L26
```

### ProvidesRoles

`Contracts/Sources/ProvidesRoles.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\ProvidesRoles extends Source
  roles(Panel $panel): iterable  // L23
```

### Source

`Contracts/Sources/Source.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Sources\Source
  id(): string  // L20
```

### SourceDescription

`Contracts/Sources/SourceDescription.php:16` · `проверить атрибуты в исходнике`

```php
class AzGuard\Contracts\Sources\SourceDescription
  __construct(public string $id, public string $class, public array $capabilities, public bool $dynamic, ?string $label = null, public array $fields = [], public ?Volatility $volatility = null)  // L30
```

### TransactionContextInitializer

`Contracts/Storage/TransactionContextInitializer.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Storage\TransactionContextInitializer
  initialize(ConnectionInterface $connection, ?string $panel = null): void  // L17
```

### AzGuardSubject

`Contracts/Subjects/AzGuardSubject.php:27` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Subjects\AzGuardSubject
  hasPermission(string|UnitEnum $permission, Model|AssignmentScopeRef|null $on = null, ?string $guard = null): bool  // L29
  hasAnyPermission(array $permissions, Model|AssignmentScopeRef|null $on = null, ?string $guard = null): bool  // L32
  hasAllPermissions(array $permissions, Model|AssignmentScopeRef|null $on = null, ?string $guard = null): bool  // L35
  permissionSet(Model|AssignmentScopeRef|null $on = null, ?string $guard = null): PermissionSet  // L37
  permissionNames(Model|AssignmentScopeRef|null $on = null, ?string $guard = null): Collection  // L40
  hasRole(string|UnitEnum|array $roles, Model|AssignmentScopeRef|null $on = null, ?string $guard = null): bool  // L43
  hasAnyRole(array $roles, Model|AssignmentScopeRef|null $on = null, ?string $guard = null): bool  // L46
  hasAllRoles(array $roles, Model|AssignmentScopeRef|null $on = null, ?string $guard = null): bool  // L49
  roleNames(Model|AssignmentScopeRef|null $on = null, ?string $guard = null): Collection  // L52
  isSuperAdmin(Model|AssignmentScopeRef|null $on = null, ?string $guard = null): bool  // L54
  grantRole(string|UnitEnum|array $roles, Model|AssignmentScopeRef|null $on = null, ?DateTimeInterface $until = null, array $fields = []): ChangeResult  // L60
  revokeRole(string|UnitEnum $role, Model|AssignmentScopeRef|AnyAssignmentScope|null $on = null): ChangeResult  // L62
  syncRoles(array $roles, Model|AssignmentScopeRef|null $on = null): ChangeResult  // L65
  grantPermission(string|UnitEnum|array $permissions, Model|AssignmentScopeRef|null $on = null, ?DateTimeInterface $until = null, array $fields = []): ChangeResult  // L71
  revokePermission(string|UnitEnum $permission, Model|AssignmentScopeRef|AnyAssignmentScope|null $on = null): ChangeResult  // L73
  syncPermissions(array $permissions, Model|AssignmentScopeRef|null $on = null): ChangeResult  // L76
  inTenant(Model|TenantRef $tenant): SubjectAccess  // L78
  azguard(): SubjectPanels  // L80
  azguardDefaultPanel(): ?string  // L82
  azguardRef(): SubjectRef  // L84
```

### SubjectDirectory

`Contracts/Subjects/SubjectDirectory.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Subjects\SubjectDirectory
  search(string $term, LookupContext $lookup, int $limit, ?string $type = null): array  // L22
  describe(SubjectRef $subject, LookupContext $lookup): ?SubjectOption  // L24
```

### SubjectResolver

`Contracts/Subjects/SubjectResolver.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Subjects\SubjectResolver
  resolve(mixed $subject): SubjectRef  // L18
  model(SubjectRef $ref): ?Model  // L20
```

### HostTenantResolver

`Contracts/Tenancy/HostTenantResolver.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Tenancy\HostTenantResolver extends TenantResolver
  current(): TenantRef  // L15
```

### TenantDirectory

`Contracts/Tenancy/TenantDirectory.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Tenancy\TenantDirectory
  search(string $term, LookupContext $lookup, int $limit): array  // L22
  describe(TenantRef $tenant, LookupContext $lookup): ?TenantOption  // L24
```

### TenantMembership

`Contracts/Tenancy/TenantMembership.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Tenancy\TenantMembership
  isMember(SubjectRef $subject, TenantRef $tenant): bool  // L18
```

### TenantResolver

`Contracts/Tenancy/TenantResolver.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Contracts\Tenancy\TenantResolver
  resolve(Request $request): ?TenantRef  // L18
```

## Diagnostics

### DoctorContext

`Diagnostics/DoctorContext.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Diagnostics\DoctorContext
  __construct(private array $panels, private array $storages, private bool $production, ?AzGuardOptions $config = null, private ?Panel $panel = null)  // L29
  panels(): array  // L40
  storages(): array  // L46
  isProduction(): bool  // L52
  config(): AzGuardOptions  // L58
  panel(): ?Panel  // L64
  forPanel(Panel $panel): self  // L70
```

## Kernel

### AccessPredicate

`Kernel/Decision/AccessPredicate.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Kernel\Decision\AccessPredicate
  static pass(): self  // L33
  static deny(): self  // L38
  static unsupported(): self  // L43
  static all(self ...$predicates): self  // L48
  static any(self ...$predicates): self  // L53
  static not(self $predicate): self  // L58
  static eq(string $column, bool|int|float|string|null $value): self  // L63
  static in(string $column, array $values): self  // L69
  static isNull(string $column): self  // L74
  static notNull(string $column): self  // L79
  static gte(string $column, bool|int|float|string $value): self  // L84
  static lt(string $column, bool|int|float|string $value): self  // L89
  static exists(string $relation, self $predicate): self  // L94
  static partition(self $allow, self $deny, self $abstain): self  // L104
  static beforePartition(self $deny, self $pass): self  // L109
  static policyResult(?bool $result): self  // L115
  static beforeResult(BeforeResult $result): self  // L124
  assertPartition(bool $before = false): void  // L132
  outcome(string $outcome): self  // L139
  static branch(Grant|RoleContribution $contribution, self $predicate): self  // L156
  assertContribution(Grant|RoleContribution $contribution): void  // L164
  isSupported(): bool  // L174
  assertBoolean(): void  // L183
```

### RestrictionResult

`Kernel/Decision/RestrictionResult.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Kernel\Decision\RestrictionResult
  static pass(): self  // L21
  static deny(string $reason): self  // L29
  denied(): bool  // L38
  reason(): ?string  // L43
```

## Laravel

### AzGuardConfigurationRegistrar

`Laravel/Registrars/AzGuardConfigurationRegistrar.php:17` · `проверить атрибуты в исходнике`

```php
class AzGuard\Laravel\Registrars\AzGuardConfigurationRegistrar implements PackageRegistrar
  register(Application $app): void  // L19
  boot(Application $app): void  // L52
```

### AzGuardExtensionRegistrar

`Laravel/Registrars/AzGuardExtensionRegistrar.php:29` · `проверить атрибуты в исходнике`

```php
class AzGuard\Laravel\Registrars\AzGuardExtensionRegistrar implements PackageRegistrar
  register(Application $app): void  // L31
  boot(Application $app): void  // L45
```

### AzGuardLaravelRegistrar

`Laravel/Registrars/AzGuardLaravelRegistrar.php:54` · `проверить атрибуты в исходнике`

```php
class AzGuard\Laravel\Registrars\AzGuardLaravelRegistrar implements PackageRegistrar
  register(Application $app): void  // L56
  boot(Application $app): void  // L58
```

### AzGuardRuntimeRegistrar

`Laravel/Registrars/AzGuardRuntimeRegistrar.php:35` · `проверить атрибуты в исходнике`

```php
class AzGuard\Laravel\Registrars\AzGuardRuntimeRegistrar implements PackageRegistrar
  register(Application $app): void  // L37
  boot(Application $app): void  // L111
```

## Panels

### AzGuardPanelProvider

`Panels/AzGuardPanelProvider.php:28` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Panels\AzGuardPanelProvider implements PackmanPanelProvider
  __construct(private ?Container $container = null)  // L33
  descriptor(): PanelDescriptor  // L35
  access(PanelContext $context, PanelReference $panel): PanelAccess  // L47
```

### PanelProvider

`Panels/PanelProvider.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
class AzGuard\Panels\PanelProvider extends ServiceProvider
  static getId(): string  // L23
  panel(PanelBuilder $panel): PanelBuilder  // L25
  register(): void  // L27
```

## Plugins

### PluginContext

`Plugins/PluginContext.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Plugins\PluginContext
  __construct(private string $panelId, private string $pluginId, private string $buildId)  // L20
  panelId(): string  // L26
  pluginId(): string  // L31
  buildId(): string  // L39
```

## Roles

### BaseRole

`Roles/BaseRole.php:26` · `kind: SpiKind::Implement, since: '1.0'`

```php
class AzGuard\Roles\BaseRole
  permissions(): array  // L38
  key(): string  // L43
  label(): string  // L61
  formerKeys(): array  // L79
  grantable(): bool  // L96
  superAdmin(): bool  // L101
  scopes(): array  // L111
  scopeRequired(): bool  // L119
  level(): int  // L127
```

### GrantedAutomatically

`Roles/GrantedAutomatically.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Roles\GrantedAutomatically
  appliesTo(Model $subject, AccessScope $scope): bool  // L18
```

### SelectsAutomaticRoleScopes

`Roles/SelectsAutomaticRoleScopes.php:22` · `kind: SpiKind::Implement, since: '2.0'`

```php
interface AzGuard\Roles\SelectsAutomaticRoleScopes
  exactAutomaticScopes(Model $subject, ?string $contextType, EvaluationContext $context): ?array  // L25
```

## Storage

### ConnectionResolverInterface

`Storage/Contracts/ConnectionResolverInterface.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface AzGuard\Storage\Contracts\ConnectionResolverInterface
  connectionName(): string  // L16
```

### Permission

`Storage/Models/Permission.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
class AzGuard\Storage\Models\Permission extends Model
  permissionKey(): PermissionKey  // L20
  displayText(string $column): ?string  // L26
```

### PermissionGrant

`Storage/Models/PermissionGrant.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
class AzGuard\Storage\Models\PermissionGrant extends Model
  permissionKey(): PermissionKey|PermissionPattern  // L24
  static azguardFields(): array  // L32
```

### RoleGrant

`Storage/Models/RoleGrant.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
class AzGuard\Storage\Models\RoleGrant extends Model
  roleKey(): RoleKey  // L23
  static azguardFields(): array  // L29
```

### IdentityColumns

`Storage/Schema/IdentityColumns.php:22` · `kind: SpiKind::Call, since: '1.0'`

```php
class AzGuard\Storage\Schema\IdentityColumns
  static identifier(Blueprint $table, string $column, int $length, StorageDescriptor $storage): ColumnDefinition  // L25
  static hostKey(Blueprint $table, string $column, StorageDescriptor $storage): ColumnDefinition  // L31
  static scope(Blueprint $table, string $scope, StorageDescriptor $storage): void  // L37
  static scopeConstraint(StorageDescriptor $storage, string $table, string $short, string $scope): void  // L50
```

## Testing

### AssignmentScopeEvaluatorContractTests

`Testing/Contracts/AssignmentScopeEvaluatorContractTests.php:52` · `kind: SpiKind::Call, since: '1.0'`

```php
trait AzGuard\Testing\Contracts\AssignmentScopeEvaluatorContractTests
  evaluatorAnswersManyChecksLikeOneInTheirOrder(): void  // L74
  evaluatorOnlyNarrows(): void  // L92
  engineAsksTheEvaluatorOnlyAboutVerifiedScopes(): void  // L102
  evaluatorDoesNotFailOnOrdinaryRequests(): void  // L128
```

### AssignmentScopeResolverContractTests

`Testing/Contracts/AssignmentScopeResolverContractTests.php:26` · `kind: SpiKind::Call, since: '1.0'`

```php
trait AzGuard\Testing\Contracts\AssignmentScopeResolverContractTests
  resolvingIsIdempotent(): void  // L45
  scopeSurvivesTheCodecAndHasNoColonInItsType(): void  // L59
  requestWithoutAScopeGivesNull(): void  // L76
```

### ChangeParticipantContractTests

`Testing/Contracts/ChangeParticipantContractTests.php:46` · `kind: SpiKind::Call, since: '1.0'`

```php
trait AzGuard\Testing\Contracts\ChangeParticipantContractTests
  participantDeclaresItsOwnTables(): void  // L58
  participantWritesOnlyThroughItsWriterWhileRecording(): void  // L79
  participantRowsRollBackWithTheOperation(): void  // L112
  participantRunsAgainOnARetryAndKeepsOnlyTheCommittedAttempt(): void  // L142
  participantIsNotCalledWithoutAnEffect(): void  // L182
```

### HookContractTests

`Testing/Contracts/HookContractTests.php:51` · `kind: SpiKind::Call, since: '1.0'`

```php
trait AzGuard\Testing\Contracts\HookContractTests
  hooksAndPipeFitTheirContracts(): void  // L100
  afterHookObservesAndWritesNothing(): void  // L124
  beforeHookAnswersWithABeforeResultAndWritesNothing(): void  // L158
  pipeWritesNothingBesidesTheWriter(): void  // L190
  cancelledChangeLeavesNoTrace(): void  // L215
```

### PluginContractTests

`Testing/Contracts/PluginContractTests.php:32` · `kind: SpiKind::Call, since: '1.0'`

```php
trait AzGuard\Testing\Contracts\PluginContractTests
  pluginHasAStableId(): void  // L48
  pluginBuildsOnACleanPanel(): void  // L58
  pluginBuildsOnTwoPanelsAndTouchesOnlyTheOneItIsAttachedTo(): void  // L66
  registerRunsOncePerPanelAndWritesNothing(): void  // L92
  pluginOutsideThePackageDoesNotTakeAReservedId(): void  // L114
  pluginKeptOffAPanelLeavesNoTraceThere(): void  // L128
```

### RestrictionContractTests

`Testing/Contracts/RestrictionContractTests.php:37` · `kind: SpiKind::Call, since: '1.0'`

```php
trait AzGuard\Testing\Contracts\RestrictionContractTests
  restrictionHasAStableKey(): void  // L59
  restrictionAnswersTheSameRequestTheSameWay(): void  // L69
  restrictionDoesNotFailOnOrdinaryRequestsAndNamesItsDenial(): void  // L87
  restrictionWritesNothingWhileItDecides(): void  // L109
```

### SourceContractTests

`Testing/Contracts/SourceContractTests.php:59` · `kind: SpiKind::Call, since: '1.0'`

```php
trait AzGuard\Testing\Contracts\SourceContractTests
  sourceVisibilityMatchesScalarAndBatch(): void  // L114
  fencedAuthorityChangesItsStateOnlyOnMutation(): void  // L169
  sourceHasAValidStableId(): void  // L221
  panelAcceptsAndDescribesTheSource(): void  // L233
  sourceAnswersOnlyForItsOwnPanel(): void  // L243
  sameVersionGivesTheSameAnswer(): void  // L260
  sourceTakesNowFromTheContext(): void  // L295
  describeMatchesWhatTheSourceGives(): void  // L325
```

### SubjectResolverContractTests

`Testing/Contracts/SubjectResolverContractTests.php:29` · `kind: SpiKind::Call, since: '1.0'`

```php
trait AzGuard\Testing\Contracts\SubjectResolverContractTests
  resolvingIsIdempotent(): void  // L48
  referenceSurvivesTheCodecAndHasNoColonInItsType(): void  // L62
  modelOfTheReferenceResolvesBackToTheSameReference(): void  // L81
  missingSubjectHasNoModel(): void  // L95
  whatIsNotASubjectIsRefused(): void  // L105
```

### CancellingPipe

`Testing/Internal/Contracts/CancellingPipe.php:17` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\CancellingPipe implements ChangePipe
  handle(Change $change, Closure $next): ChangeResult  // L19
```

### ContractContext

`Testing/Internal/Contracts/ContractContext.php:23` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\ContractContext implements EvaluationContext
  __construct(private Panel $panel, private AccessScope $scope, private DateTimeImmutable $now)  // L25
  panel(): Panel  // L27
  scope(): AccessScope  // L32
  scopes(): array  // L37
  resource(): ?object  // L42
  state(): CodeStateToken  // L47
  now(): DateTimeImmutable  // L52
  subjectModel(): ?Model  // L57
  actor(): ActorRef  // L62
  actorModel(): ?Model  // L67
  role(): ?BaseRole  // L72
  grant(): Grant|RoleContribution|null  // L77
  matchingGrants(): array  // L82
```

### ContractOtherPanel

`Testing/Internal/Contracts/ContractOtherPanel.php:17` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\ContractOtherPanel extends PanelProvider
  static getId(): string  // L22
  panel(PanelBuilder $panel): PanelBuilder  // L27
```

### ContractPanel

`Testing/Internal/Contracts/ContractPanel.php:17` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\ContractPanel extends PanelProvider
  static getId(): string  // L22
  panel(PanelBuilder $panel): PanelBuilder  // L27
```

### ContractWorld

`Testing/Internal/Contracts/ContractWorld.php:28` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\ContractWorld
  static build(?Closure $contract = null, ?Closure $other = null, ?Closure $all = null): PanelRegistry  // L41
  static panel(?Closure $configure = null): Panel  // L75
  static reset(): void  // L80
  static subject(int $id = 1): FakeSubject  // L85
  static decide(Panel $panel, Model $subject, string|UnitEnum $permission): Decision  // L91
  static snapshot(Panel $panel): array  // L101
  static rowCounts(): array  // L127
  static writesDuring(Closure $work): array  // L172
```

### CountedRowsWriter

`Testing/Internal/Contracts/CountedRowsWriter.php:14` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\CountedRowsWriter implements OwnedRowsWriter
  __construct(private OwnedRowsWriter $rows, private Closure $through)  // L17
  storage(): StorageDescriptor  // L19
  insert(string $table, array $rows): void  // L24
```

### EvaluatorSpy

`Testing/Internal/Contracts/EvaluatorSpy.php:14` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\EvaluatorSpy implements AssignmentScopeEvaluator
  __construct(private readonly AssignmentScopeEvaluator $evaluator)  // L19
  validate(AssignmentScopeDefinition $definition, ?AssignmentScopeDefinition $registered): void  // L21
  allows(AssignmentScopeRuntime $runtime, ResolvedAssignmentScope $resolved): bool  // L26
  allowsMany(array $checks): array  // L33
  drainAsked(): array  // L43
```

### ObservedPipe

`Testing/Internal/Contracts/ObservedPipe.php:23` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\ObservedPipe implements ChangePipe
  __construct(private readonly ChangePipe|Closure|string $pipe)  // L32
  handle(Change $change, Closure $next): ChangeResult  // L41
```

### ObservedPlugin

`Testing/Internal/Contracts/ObservedPlugin.php:19` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\ObservedPlugin implements Plugin
  __construct(private Plugin $plugin, private readonly Closure $observe)  // L22
  __clone(): void  // L24
  id(): string  // L29
  register(PanelBuilder $panel, PluginContext $context): void  // L34
```

### WriteLog

`Testing/Internal/Contracts/WriteLog.php:13` · `проверить атрибуты в исходнике`

```php
class AzGuard\Testing\Internal\Contracts\WriteLog
  static isWrite(string $sql): bool  // L20
```
