# axiomasoft/corex · исходные типы и методы

`corex@84374d24600ddf9b76261a249f479024417a67a2` · `packages/core/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Audit

### AuditLogger

`Audit/Contracts/AuditLogger.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Audit\Contracts\AuditLogger
  record(AuditEntry $entry): void  // L19
```

### AuditRetention

`Audit/Contracts/AuditRetention.php:21` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Audit\Contracts\AuditRetention
  olderThan(): ?DateTimeImmutable  // L23
```

### Auditable

`Audit/Contracts/Auditable.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Audit\Contracts\Auditable
  auditExcept(): array  // L22
  auditSensitive(): array  // L29
```

### CurrentActor

`Audit/Contracts/CurrentActor.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Audit\Contracts\CurrentActor
  static type(): ActorType  // L15
  static id(): ?string  // L20
  static context(): array  // L26
```

### SynchronousAuditWriter

`Audit/Contracts/SynchronousAuditWriter.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Audit\Contracts\SynchronousAuditWriter
  record(AuditEntry $entry, string $connectionName): void  // L15
```

### AuditRegistrar

`Audit/Laravel/AuditRegistrar.php:29` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Audit\Laravel\AuditRegistrar implements PackageRegistrar
  register(Application $app): void  // L32
  boot(Application $app): void  // L47
```

### AuditRegistration

`Audit/Laravel/AuditRegistration.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Audit\Laravel\AuditRegistration
  static observe(string $model): void  // L17
```

### AuditWriteExemption

`Audit/Laravel/AuditWriteExemption.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Audit\Laravel\AuditWriteExemption
  static permits(Model $model): bool  // L16
```

### HasAuditLog

`Audit/Laravel/HasAuditLog.php:24` · `kind: SpiKind::Call, since: '1.0'`

```php
trait CoreX\Audit\Laravel\HasAuditLog
  static bootHasAuditLog(): void  // L26
  auditExcept(): array  // L51
  auditSensitive(): array  // L61
```

## Config

### ConfigRegistrar

`Config/Laravel/ConfigRegistrar.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Config\Laravel\ConfigRegistrar implements PackageRegistrar
  register(Application $app): void  // L22
  boot(Application $app): void  // L32
```

### CoreOptionsParser

`Config/Laravel/CoreOptionsParser.php:38` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Config\Laravel\CoreOptionsParser
  static fromArray(array $config): CoreOptions  // L41
```

## Context

### AccountConnectionResolver

`Context/Contracts/AccountConnectionResolver.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Contracts\AccountConnectionResolver
  resolve(AccountRef $account): DatabaseConnectionConfig  // L20
```

### CentralWorkRunner

`Context/Contracts/CentralWorkRunner.php:12` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\CentralWorkRunner
  run(Closure $work): mixed  // L22
```

### ControlStoreIsolation

`Context/Contracts/ControlStoreIsolation.php:12` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\ControlStoreIsolation
  verify(ConnectionInterface $control, string $deploymentId): void  // L15
```

### CurrentWorkScope

`Context/Contracts/CurrentWorkScope.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\CurrentWorkScope
  assert(DataScope $scope, ?ConnectionInterface $connection = null): TenantContext  // L16
```

### DataScopeFactory

`Context/Contracts/DataScopeFactory.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\DataScopeFactory
  forCurrentPrincipal(TenantContext $context): DataScope  // L15
```

### IdentityPasswordRehasher

`Context/Contracts/IdentityPasswordRehasher.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Contracts\IdentityPasswordRehasher
  rehash(string $identityId, string $expectedHash, string $replacementHash, string $table, array $columns, ?string $connection): void  // L20
```

### ImpersonationGuard

`Context/Contracts/ImpersonationGuard.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Context\Contracts\ImpersonationGuard
  assertAllowed(ImpersonationRestrictedAction $action): void  // L14
  denies(ImpersonationRestrictedAction $action): bool  // L16
```

### ImpersonationService

`Context/Contracts/ImpersonationService.php:22` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Contracts\ImpersonationService
  start(string $grantId, string $staffIdentityId): void  // L30
  stop(): void  // L33
  active(): ?string  // L36
  state(): ?ImpersonationState  // L39
```

### NamedWorkPrincipal

`Context/Contracts/NamedWorkPrincipal.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\NamedWorkPrincipal
  run(TenantContext $context, string $serviceId, Closure $work): mixed  // L24
```

### PhysicalBindingVerifier

`Context/Contracts/PhysicalBindingVerifier.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\PhysicalBindingVerifier
  verify(PhysicalBinding $binding, TenantContext $context, ConnectionInterface $connection): void  // L17
```

### Principal

`Context/Contracts/Principal.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Contracts\Principal
  principalType(): PrincipalType  // L19
  principalId(): string  // L21
```

### ProviderEffectLedger

`Context/Contracts/ProviderEffectLedger.php:17` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\ProviderEffectLedger
  reserve(DataScope $scope, ProviderAttempt $attempt): AdmissionTicket  // L19
  inspect(ProviderEffectRef $effect): ?ProviderEffectStatus  // L21
  observe(AdmissionTicket $ticket, ProviderObservation $observation): void  // L23
```

### ProviderEffectRecovery

`Context/Contracts/ProviderEffectRecovery.php:15` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\ProviderEffectRecovery
  assertReceipt(ProviderEffectStatus $status, ConnectionInterface $connection): TenantContext  // L17
  recover(ProviderEffectRef $effect): bool  // L19
```

### ProviderReceiptProjector

`Context/Contracts/ProviderReceiptProjector.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\ProviderReceiptProjector
  owner(): string  // L15
  lookup(ProviderEffectStatus $status): ?ProviderObservation  // L17
  project(ProviderEffectStatus $status): ?string  // L20
```

### ProviderRecoveryAuthority

`Context/Contracts/ProviderRecoveryAuthority.php:12` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\ProviderRecoveryAuthority
  authorize(ProviderEffectRef $effect): void  // L15
```

### ScopeAdmission

`Context/Contracts/ScopeAdmission.php:16` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\ScopeAdmission
  acquire(DataScope $scope, OperationKey $key, AdmissionKind $kind): AdmissionTicket  // L18
  settle(AdmissionTicket $ticket, AttemptEvidence $evidence): void  // L20
```

### ScopeAuthority

`Context/Contracts/ScopeAuthority.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\ScopeAuthority
  resolve(AccountRef $account): PhysicalBinding  // L15
```

### StoredWorkIssuer

`Context/Contracts/StoredWorkIssuer.php:13` · `kind: SpiKind::Call, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\StoredWorkIssuer
  issue(DataScope $scope, string $owner, string $reference): StoredWorkProof  // L15
```

### StoredWorkRunner

`Context/Contracts/StoredWorkRunner.php:16` · `kind: SpiKind::Call, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\StoredWorkRunner
  runStored(DataScope $scope, StoredWorkProof $proof, Closure $work, ?OperationKey $attempt = null): mixed  // L26
```

### TenancyManager

`Context/Contracts/TenancyManager.php:33` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Contracts\TenancyManager
  context(): ?TenantContext  // L39
  initialized(): bool  // L41
  initialize(AccountRef $account): void  // L43
  setWorkspace(?WorkspaceRef $workspace): void  // L49
  end(): void  // L51
  runFor(AccountRef $account, ?WorkspaceRef $workspace, Closure $callback): mixed  // L63
```

### TenantContextResolver

`Context/Contracts/TenantContextResolver.php:16` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Contracts\TenantContextResolver
  current(): TenantContext  // L18
```

### TenantDatabaseLifecycle

`Context/Contracts/TenantDatabaseLifecycle.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Contracts\TenantDatabaseLifecycle
  export(AccountRef $account, string $kind): string  // L20
  drop(AccountRef $account): void  // L27
```

### TenantDatabaseProvisioner

`Context/Contracts/TenantDatabaseProvisioner.php:19` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Contracts\TenantDatabaseProvisioner
  provision(ProvisionParams $params): void  // L21
```

### WorkPrincipalAuthority

`Context/Contracts/WorkPrincipalAuthority.php:15` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\WorkPrincipalAuthority
  current(TenantContext $context): ScopePrincipal  // L17
  run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed  // L26
```

### WorkScopeDirectory

`Context/Contracts/WorkScopeDirectory.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\WorkScopeDirectory
  account(string $accountId): AccountRef  // L15
  workspace(string $workspaceId): WorkspaceRef  // L18
```

### WorkScopeRunner

`Context/Contracts/WorkScopeRunner.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Context\Contracts\WorkScopeRunner
  run(DataScope $scope, Closure $work): mixed  // L22
```

### AccountRef

`Context/Data/AccountRef.php:14` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Data\AccountRef
  __construct(public string $id, public string $slug, public string $status, public array $features, public array $limits)  // L20
```

### PhysicalBinding

`Context/Data/PhysicalBinding.php:14` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Data\PhysicalBinding
  __construct(public string $deploymentId, public string $bindingId, public int $bindingGeneration, public string $accountIncarnation, public string $restoreEpoch, public string $mode = 'open', public int $controlRevision = 1)  // L16
  assertScope(DataScope $scope): void  // L32
```

### ScopePrincipal

`Context/Data/ScopePrincipal.php:11` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Data\ScopePrincipal
  __construct(public string $kind, public string $id)  // L13
```

### TenantContext

`Context/Data/TenantContext.php:16` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Data\TenantContext implements ContextScopeInterface
  __construct(public AccountRef $account, public ?WorkspaceRef $workspace = null, private bool $boxed = false)  // L18
  id(): string  // L28
  isBoxed(): bool  // L33
  forWorkspace(WorkspaceRef $workspace): self  // L38
```

### AuthenticatedWorkPrincipal

`Context/Internal/AuthenticatedWorkPrincipal.php:18` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Internal\AuthenticatedWorkPrincipal implements WorkPrincipalAuthority
  __construct(private Factory $auth)  // L20
  current(TenantContext $context): ScopePrincipal  // L22
  run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed  // L33
```

### RequiredPhysicalBindingVerifier

`Context/Internal/RequiredPhysicalBindingVerifier.php:15` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Internal\RequiredPhysicalBindingVerifier implements PhysicalBindingVerifier
  verify(PhysicalBinding $binding, TenantContext $context, ConnectionInterface $connection): void  // L17
```

### VerifiedWorkScope

`Context/Internal/VerifiedWorkScope.php:43` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Internal\VerifiedWorkScope implements CurrentWorkScope, DataScopeFactory, ProviderEffectRecovery, StoredWorkRunner, WorkScopeRunner
  __construct(private Closure $application)  // L46
  forCurrentPrincipal(TenantContext $context): DataScope  // L48
  assert(DataScope $scope, ?ConnectionInterface $connection = null): TenantContext  // L60
  run(DataScope $scope, Closure $work): mixed  // L89
  runStored(DataScope $scope, StoredWorkProof $proof, Closure $work, ?OperationKey $attempt = null): mixed  // L94
  assertReceipt(ProviderEffectStatus $status, ConnectionInterface $connection): TenantContext  // L101
  recover(ProviderEffectRef $effect): bool  // L118
```

### ContextRegistrar

`Context/Laravel/ContextRegistrar.php:54` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Context\Laravel\ContextRegistrar implements PackageRegistrar
  register(Application $app): void  // L57
  boot(Application $app): void  // L90
```

### DatabaseScopeControl

`Context/Laravel/DatabaseScopeControl.php:47` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Context\Laravel\DatabaseScopeControl implements ProviderEffectLedger, ScopeAdmission, ScopeAuthority
  __construct(private DatabaseManager $database, private ScopeOptions $options, private DataScopeCodec $codec, private ClockInterface $clock, private ?ControlStoreIsolation $isolation = null)  // L49
  resolve(AccountRef $account): PhysicalBinding  // L51
  register(string $accountId, PhysicalBinding $binding): void  // L56
  acquire(DataScope $scope, OperationKey $key, AdmissionKind $kind): AdmissionTicket  // L64
  withLifecycleLock(DataScope $scope, Closure $work): mixed  // L82
  reserve(DataScope $scope, ProviderAttempt $attempt): AdmissionTicket  // L155
  reserveTargets(DataScope $scope, ProviderAttempt $attempt, array $targets): AdmissionTicket  // L161
  receiptTicket(AdmissionTicket $provider): AdmissionTicket  // L174
  inspect(ProviderEffectRef $effect): ?ProviderEffectStatus  // L243
  observe(AdmissionTicket $ticket, ProviderObservation $observation): void  // L287
  settle(AdmissionTicket $ticket, AttemptEvidence $evidence): void  // L395
  enlistTargets(AdmissionTicket $ticket, array $targets): void  // L437
  fenceModule(DataScope $scope, ModuleRef $target, string $plan, ?string $predecessor): void  // L468
  moduleClosure(DataScope $scope, ModuleRef $target): ?string  // L486
  reopenModule(DataScope $scope, ModuleRef $target, string $expected): void  // L494
  outstandingReferences(DataScope $scope, ModuleRef $target): array  // L512
  close(string $accountId, int $expectedRevision): int  // L563
  drain(string $accountId, int $expectedRevision): int  // L568
  reopen(string $accountId, int $expectedRevision, PhysicalBinding $binding, Closure $verify): int  // L586
```

### ScopeControlSchema

`Context/Laravel/ScopeControlSchema.php:13` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Context\Laravel\ScopeControlSchema
  static upgradeLifecycle(Connection $control): void  // L16
  static install(Connection $control): void  // L29
```

### ScopeOptions

`Context/Laravel/ScopeOptions.php:10` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Laravel\ScopeOptions
  __construct(public ?string $deploymentId, public ?string $controlConnection, public array $tenantJobs, public array $centralJobs)  // L14
```

### WorkAuthentication

`Context/Laravel/WorkAuthentication.php:21` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Context\Laravel\WorkAuthentication
  __construct(private Application $app)  // L23
  run(?Authenticatable $principal, Closure $work, ?UserProvider $provider = null): mixed  // L28
```

### WorkQueueBoundary

`Context/Laravel/WorkQueueBoundary.php:34` · `проверить атрибуты в исходнике`

```php
class CoreX\Context\Laravel\WorkQueueBoundary
  __construct(private readonly WorkQueueHandlers $handlers, private readonly Closure $application)  // L40
  stamp(array $payload): array  // L45
  processing(JobProcessing $event): void  // L79
  finished(JobAttempted $event): void  // L138
  invoke(Job $job, Closure $callback): mixed  // L149
```

### WorkQueueHandlers

`Context/Laravel/WorkQueueHandlers.php:12` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Context\Laravel\WorkQueueHandlers
  __construct(ScopeOptions $options)  // L17
  tenant(string $handler): void  // L26
  central(string $handler): void  // L31
  mode(string $handler): string  // L36
```

### WorkspaceScopeProvider

`Context/Laravel/WorkspaceScopeProvider.php:19` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Context\Laravel\WorkspaceScopeProvider
  scopeClass(): string  // L22
```

## Пакет

### CoreServiceProvider

`CoreServiceProvider.php:34` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\CoreServiceProvider extends ServiceProvider
  register(): void  // L57
  boot(): void  // L71
```

## Data

### DataScopeAuthorizer

`Data/Contracts/DataScopeAuthorizer.php:16` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Data\Contracts\DataScopeAuthorizer
  authorize(DataScope $scope, RecordRef $record, FieldSelection $fields, FieldUse $use): DataScopeAccessDecision  // L18
```

### DataScopeCodec

`Data/Contracts/DataScopeCodec.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Data\Contracts\DataScopeCodec
  encode(DataScope $scope): array  // L15
  decode(array $payload): DataScope  // L18
```

### FieldUsePolicy

`Data/Contracts/FieldUsePolicy.php:15` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Data\Contracts\FieldUsePolicy
  plan(DataScope $scope, EntityHandle $entity, FieldUseRequest $request): FieldUsePlan  // L17
```

### FieldUseSnapshot

`Data/Contracts/FieldUseSnapshot.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Data\Contracts\FieldUseSnapshot extends FieldUsePolicy
  inSnapshot(DataScope $scope, EntityHandle $entity, Closure $read): mixed  // L25
```

### DataScope

`Data/Data/DataScope.php:11` · `проверить атрибуты в исходнике`

```php
class CoreX\Data\Data\DataScope implements DurablePayload
  __construct(public string $deploymentId, public string $accountId, public ?string $workspaceId, public string $bindingId, public int $bindingGeneration, public string $accountIncarnation, public string $restoreEpoch, public string $principalKind, public string $principalId)  // L15
```

### ScopeIdentity

`Data/Data/ScopeIdentity.php:11` · `проверить атрибуты в исходнике`

```php
class CoreX\Data\Data\ScopeIdentity
  static opaque(string $value): void  // L13
  static principal(string $kind, string $id): void  // L20
  static physical(string $deployment, string $binding, int $generation, string $incarnation, string $epoch): void  // L29
```

### InvalidScopePayload

`Data/Exceptions/InvalidScopePayload.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Data\Exceptions\InvalidScopePayload extends CodedException
  static unsupportedVersion(int $version): self  // L17
  static missing(string $key): self  // L22
  errorDescriptor(): ErrorDescriptor  // L27
```

### DataRegistrar

`Data/Laravel/DataRegistrar.php:22` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Data\Laravel\DataRegistrar implements PackageRegistrar
  register(Application $app): void  // L25
  boot(Application $app): void  // L33
```

### JsonDocuments

`Data/Laravel/JsonDocuments.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Data\Laravel\JsonDocuments
  static capture(mixed $value): JsonDocument  // L16
  static nullable(mixed $value): ?JsonDocument  // L25
  static optionalArray(?JsonDocument $value): ?array  // L31
  static map(JsonDocument $value): array  // L37
  static optionalMap(?JsonDocument $value): ?array  // L52
  static list(JsonDocument $value): array  // L58
  static maps(JsonDocument $value): array  // L70
  static decode(JsonDocument $value): mixed  // L90
  static array(JsonDocument $value): array  // L96
  static decodeTree(array $value): array  // L110
```

## Database

### DatabaseRegistrar

`Database/Laravel/DatabaseRegistrar.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Database\Laravel\DatabaseRegistrar implements PackageRegistrar
  register(Application $app): void  // L21
```

## Departments

### DepartmentRepository

`Departments/Contracts/DepartmentRepository.php:21` · `проверить атрибуты в исходнике`

```php
interface CoreX\Departments\Contracts\DepartmentRepository
  find(string $id): ?Department  // L23
  subtree(string $departmentId): array  // L32
  primaryOf(string $userId): ?Department  // L35
  move(string $departmentId, ?string $newParentId): void  // L48
```

### DepartmentMoved

`Departments/Events/DepartmentMoved.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Departments\Events\DepartmentMoved extends DomainEvent
  __construct(public readonly string $departmentId, public readonly string $oldPath, public readonly string $newPath)  // L20
  static name(): string  // L29
```

### DepartmentQueries

`Departments/Laravel/DepartmentQueries.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Departments\Laravel\DepartmentQueries
  static table(): string  // L16
  static path(string $id): ?string  // L21
  static subtreeIds(string $path): Builder  // L28
  static contains(string $id, string $path): bool  // L35
```

### DepartmentsRegistrar

`Departments/Laravel/DepartmentsRegistrar.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Departments\Laravel\DepartmentsRegistrar implements PackageRegistrar
  register(Application $app): void  // L21
  boot(Application $app): void  // L27
```

## Features

### FeatureFlags

`Features/Contracts/FeatureFlags.php:22` · `проверить атрибуты в исходнике`

```php
interface CoreX\Features\Contracts\FeatureFlags
  active(string $key, ?SettingsScope $scope = null): bool  // L24
  value(string $key, ?SettingsScope $scope = null): JsonDocument  // L27
  define(FeatureFlagDefinition $def): void  // L30
```

### FeatureFlagToggled

`Features/Events/FeatureFlagToggled.php:21` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Features\Events\FeatureFlagToggled extends DomainEvent
  __construct(public readonly string $key, public readonly ?SettingsScope $scope, public readonly bool $isEnabled)  // L23
  static name(): string  // L32
```

### FeaturesRegistrar

`Features/Laravel/FeaturesRegistrar.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Features\Laravel\FeaturesRegistrar implements PackageRegistrar
  register(Application $app): void  // L21
  boot(Application $app): void  // L27
```

## Foundation

### DeploymentOwners

`Foundation/Contracts/DeploymentOwners.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\DeploymentOwners
  freeze(ModuleRef $provider, PlanDigest $installed, PlanDigest $proposed): string  // L17
  owners(string $revision): array  // L20
  certify(string $revision, string $owner, ModuleRef $provider): string  // L23
  seal(string $revision, ModuleRef $provider, PlanDigest $installed, PlanDigest $proposed, array $receipts): RemovalApproval  // L26
  promote(RemovalApproval $approval, PlanDigest $installed): void  // L29
```

### LifecycleInventory

`Foundation/Contracts/LifecycleInventory.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\LifecycleInventory
  scopes(DataScope $operator, ModuleRef $target): array  // L17
  owners(DataScope $scope, ModuleRef $target): array  // L20
  revision(DataScope $operator, ModuleRef $target): string  // L23
  run(DataScope $scope, Closure $operation): mixed  // L26
```

### LifecyclePlans

`Foundation/Contracts/LifecyclePlans.php:18` · `kind: SpiKind::Call, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\LifecyclePlans
  plan(DataScope $scope, ModuleId $module, LifecycleAction $action): LifecyclePlan  // L20
  inspect(DataScope $scope, LifecyclePlanRef $ref): LifecycleStatus  // L22
  apply(DataScope $scope, LifecyclePlanRef $ref, PlanDigest $digest): LifecycleStatus  // L24
```

### ModuleReferences

`Foundation/Contracts/ModuleReferences.php:15` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\ModuleReferences
  owner(): string  // L17
  scan(ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage  // L19
```

### ModuleTableReferences

`Foundation/Contracts/ModuleTableReferences.php:12` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\ModuleTableReferences extends ModuleReferences
  moduleTables(): array  // L15
```

### ProviderRemovalGate

`Foundation/Contracts/ProviderRemovalGate.php:14` · `kind: SpiKind::Call, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\ProviderRemovalGate
  prepare(ModuleRef $provider, PlanDigest $installed, PlanDigest $proposed): RemovalApproval  // L16
  consume(RemovalApproval $approval, PlanDigest $installed): void  // L18
```

### ReferenceAdmission

`Foundation/Contracts/ReferenceAdmission.php:16` · `kind: SpiKind::Call, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\ReferenceAdmission
  enlist(DataScope $scope, ConnectionInterface $connection, ModuleRef $target, ModuleRef ...$also): void  // L18
  reserve(DataScope $scope, ProviderAttempt $attempt, ModuleRef $target, ModuleRef ...$also): AdmissionTicket  // L20
```

### ReferenceCleanup

`Foundation/Contracts/ReferenceCleanup.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\ReferenceCleanup
  lookup(DataScope $scope, CleanupAction $action): ?CleanupReceipt  // L16
  cleanup(DataScope $scope, CleanupAction $action): CleanupReceipt  // L19
```

### ReferenceExclusion

`Foundation/Contracts/ReferenceExclusion.php:15` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\ReferenceExclusion
  hold(DataScope $scope, ModuleRef $module, LifecyclePlanRef $plan, ?OwnerLease $previous): OwnerLease  // L17
  verify(DataScope $scope, OwnerLease $lease): void  // L20
  release(DataScope $scope, OwnerLease $lease): void  // L22
```

### ReferenceOwners

`Foundation/Contracts/ReferenceOwners.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Foundation\Contracts\ReferenceOwners
  resolve(DataScope $scope, string $producer, string $kind, array $witness): array  // L22
```

### ConsoleRegistrar

`Foundation/Laravel/ConsoleRegistrar.php:22` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Foundation\Laravel\ConsoleRegistrar implements PackageRegistrar
  register(Application $app): void  // L25
  boot(Application $app): void  // L28
```

### PackmanRegistrar

`Foundation/Laravel/PackmanRegistrar.php:47` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Foundation\Laravel\PackmanRegistrar implements PackageRegistrar
  register(Application $app): void  // L52
```

### ReferenceWrites

`Foundation/Laravel/ReferenceWrites.php:31` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Foundation\Laravel\ReferenceWrites
  static assertCleanup(DataScope $scope, CleanupAction $action): void  // L33
  static cleanupLease(DataScope $scope, CleanupAction $action, string $owner): OwnerLease  // L43
  static current(): DataScope  // L51
  static enlist(ConnectionInterface $connection, DataScope $scope, string $producer, string $kind, array $witness = []): void  // L59
  static enlistFeatureDefault(ConnectionInterface $db, FeatureFlagDefinition $def): void  // L65
  static reserveEffect(DataScope $scope, ProviderAttempt $attempt, string $producer, ProviderEffectLedger $ledger): AdmissionTicket  // L87
  static reserve(DataScope $scope, ProviderAttempt $attempt, string $producer, string $kind, array $witness): AdmissionTicket  // L102
  static targets(DataScope $scope, string $producer, string $kind, array $witness): array  // L113
```

### SqlReferenceInventory

`Foundation/Laravel/SqlReferenceInventory.php:27` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Foundation\Laravel\SqlReferenceInventory
  static scan(string $owner, array $tables, ModuleRef $module, DataScope $scope, ?ReferenceCursor $after): ReferencePage  // L32
```

## Invocation

### OperationHandler

`Invocation/Contracts/OperationHandler.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Invocation\Contracts\OperationHandler
  handle(RequestContext $context, array $input, array $parameters): array  // L24
```

### RequestContext

`Invocation/Contracts/RequestContext.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Invocation\Contracts\RequestContext
  tenant(): TenantContext  // L17
  principal(): Principal  // L19
  metadata(): InvocationMetadata  // L21
```

### OperationDefinitionValidator

`Invocation/OperationDefinitionValidator.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Invocation\OperationDefinitionValidator
  static validate(Api $api): void  // L17
  static validateRoutePair(Api $first, Api $second): void  // L49
  static assertJsonValue(mixed $value): void  // L325
```

## Messaging

### BrokerDeliverySource

`Messaging/Contracts/BrokerDeliverySource.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Messaging\Contracts\BrokerDeliverySource
  read(ConsumerId $consumer, string $restrictedRef): ?string  // L16
  quarantine(ConsumerId $consumer, string $restrictedRef, string $rawDigest, string $reason): void  // L19
```

### BrokerReceiver

`Messaging/Contracts/BrokerReceiver.php:16` · `kind: SpiKind::Call, since: '2.0.0'`

```php
interface CoreX\Messaging\Contracts\BrokerReceiver
  consume(ConsumerId $consumer, string $restrictedRef, Closure $apply): BrokerReceipt  // L19
```

### Cancellable

`Messaging/Contracts/Cancellable.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\Cancellable
  cancel(): void  // L17
  isCancelled(): bool  // L19
```

### CloudEventCodec

`Messaging/Contracts/CloudEventCodec.php:25` · `проверить атрибуты в исходнике`

```php
interface CoreX\Messaging\Contracts\CloudEventCodec
  encode(MessageEnvelope $message): string  // L27
  encodeExternal(MessageEnvelope $message, array $data): string  // L30
  decode(string $json): MessageEnvelope  // L33
```

### Inbox

`Messaging/Contracts/Inbox.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\Inbox
  claim(ConnectionInterface $connection, ConsumerId $consumer, MessageEnvelope $message): bool  // L18
```

### MessageContractRegistry

`Messaging/Contracts/MessageContractRegistry.php:19` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\MessageContractRegistry
  has(string $name, int $version): bool  // L21
  get(string $name, int $version): MessageContract  // L24
  all(): array  // L27
```

### MessagePublisher

`Messaging/Contracts/MessagePublisher.php:21` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\MessagePublisher
  publish(MessageEnvelope $message): void  // L23
```

### Outbox

`Messaging/Contracts/Outbox.php:18` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\Outbox
  append(ConnectionInterface $connection, MessageEnvelope $message): void  // L20
```

### OutboxRelay

`Messaging/Contracts/OutboxRelay.php:20` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\OutboxRelay
  lease(string $leaseOwner, int $batchSize): array  // L23
  assertClaim(LeasedMessage $message): void  // L25
  quarantine(LeasedMessage $message, Throwable $error): void  // L27
  markPublished(LeasedMessage $message): void  // L29
  releaseWithBackoff(LeasedMessage $message, Throwable $error): void  // L31
```

### PubSub

`Messaging/Contracts/PubSub.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\PubSub
  publish(string $channel, array $payload): void  // L20
  subscribe(string $channel, Closure $handler): void  // L28
```

### TraceContextBridge

`Messaging/Contracts/TraceContextBridge.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\TraceContextBridge
  inject(array $metadata): array  // L19
  linkedConsumer(array $metadata, OperationContext $operation, Closure $work): mixed  // L30
```

### WorkerRuntime

`Messaging/Contracts/WorkerRuntime.php:25` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Messaging\Contracts\WorkerRuntime
  isOctane(): bool  // L32
  runningInConsole(): bool  // L35
```

### DomainEvent

`Messaging/Events/DomainEvent.php:23` · `kind: SpiKind::Implement, since: '1.0'`

```php
class CoreX\Messaging\Events\DomainEvent
  __construct(?TenantContext $tenant = null)  // L31
  static name(): string  // L41
```

### InboxRetention

`Messaging/Laravel/InboxRetention.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Messaging\Laravel\InboxRetention
  __construct(private ConnectionInterface $connection, private CurrentWorkScope $current, private string $table = 'sys_inbox_messages')  // L19
  forget(DataScope $scope, ConsumerId $consumer, string $source, array $messageIds): int  // L30
```

### MessagingRegistrar

`Messaging/Laravel/MessagingRegistrar.php:45` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Messaging\Laravel\MessagingRegistrar implements PackageRegistrar
  register(Application $app): void  // L48
  boot(Application $app): void  // L110
```

### PubSubAdapters

`Messaging/Laravel/PubSubAdapters.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Messaging\Laravel\PubSubAdapters
  static redisAvailable(): bool  // L15
```

### DurablePayloadPromotedPropertyRule

`Messaging/PHPStan/Rules/DurablePayloadPromotedPropertyRule.php:24` · `kind: SpiKind::Implement, since: '1.0'`

```php
class CoreX\Messaging\PHPStan\Rules\DurablePayloadPromotedPropertyRule implements Rule
  getNodeType(): string  // L26
  processNode(Node $node, Scope $scope): array  // L35
```

### DurablePayloadRule

`Messaging/PHPStan/Rules/DurablePayloadRule.php:24` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Messaging\PHPStan\Rules\DurablePayloadRule implements Rule
  getNodeType(): string  // L30
  processNode(Node $node, Scope $scope): array  // L39
```

### MessagingFixtures

`Messaging/Testing/MessagingFixtures.php:25` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Messaging\Testing\MessagingFixtures
  static contracts(array $contracts): MessageContractRegistry  // L28
  static inbox(CurrentWorkScope $current, MessageContractRegistry $contracts, ClockInterface $clock): Inbox  // L33
  static outbox(CurrentWorkScope $current, StoredWorkIssuer $issuer, MessageContractRegistry $contracts, ClockInterface $clock, DataScopeCodec $scopes, ?TraceContextBridge $traces = null): Outbox  // L38
```

## Observability

### OperationObserver

`Observability/Contracts/OperationObserver.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Observability\Contracts\OperationObserver
  started(OperationStarted $event): void  // L16
  completed(OperationCompleted $event): void  // L18
  failed(OperationFailed $event): void  // L20
```

### TracePropagation

`Observability/Contracts/TracePropagation.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Observability\Contracts\TracePropagation
  inject(array $metadata): array  // L20
  linkedConsumer(array $metadata, OperationContext $operation, Closure $work): mixed  // L29
```

### ObservabilityRegistrar

`Observability/Laravel/ObservabilityRegistrar.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Observability\Laravel\ObservabilityRegistrar implements PackageRegistrar
  register(Application $app): void  // L22
  boot(Application $app): void  // L29
```

## Scheduling

### DueWakeupHandler

`Scheduling/Contracts/DueWakeupHandler.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Scheduling\Contracts\DueWakeupHandler
  handle(WakeupDelivery $delivery): void  // L14
```

### DueWakeupSource

`Scheduling/Contracts/DueWakeupSource.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Scheduling\Contracts\DueWakeupSource
  nextDue(TenantContext $context): ?DateTimeImmutable  // L18
  sweep(TenantContext $context, DateTimeImmutable $now, int $limit): SweepResult  // L20
```

### DueWakeupSweeper

`Scheduling/Contracts/DueWakeupSweeper.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Scheduling\Contracts\DueWakeupSweeper
  sweep(TenantContext $context, int $limit): SweepResult  // L17
  nextDue(TenantContext $context): ?DateTimeImmutable  // L19
```

### WakeupScheduleHint

`Scheduling/Contracts/WakeupScheduleHint.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Scheduling\Contracts\WakeupScheduleHint
  scheduled(TenantContext $context, DateTimeImmutable $fireAt): void  // L18
```

### WakeupScheduler

`Scheduling/Contracts/WakeupScheduler.php:16` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Scheduling\Contracts\WakeupScheduler
  schedule(WakeupRequest $request): ScheduleResult  // L18
  cancel(DataScope $scope, WakeupIdentity $identity): CancelResult  // L20
```

## Settings

### SettingsRepository

`Settings/Contracts/SettingsRepository.php:16` · `проверить атрибуты в исходнике`

```php
interface CoreX\Settings\Contracts\SettingsRepository
  get(string $namespace, string $key, ?SettingsScope $scope = null, ?JsonDocument $default = null): JsonDocument  // L18
  set(string $namespace, string $key, JsonDocument $value, ?SettingsScope $scope = null): void  // L20
  forget(string $namespace, string $key, ?SettingsScope $scope = null): void  // L22
  all(string $namespace, ?SettingsScope $scope = null): array  // L25
```

### SettingChanged

`Settings/Events/SettingChanged.php:27` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Settings\Events\SettingChanged extends DomainEvent
  __construct(public readonly string $namespace, public readonly string $key, public readonly SettingScope $scopeType, public readonly ?string $scopeId, JsonDocument $old, JsonDocument $new, public readonly bool $sensitive)  // L37
  static name(): string  // L52
```

### NullSettingDefaultsProvider

`Settings/Internal/NullSettingDefaultsProvider.php:18` · `проверить атрибуты в исходнике`

```php
class CoreX\Settings\Internal\NullSettingDefaultsProvider implements SettingDefaultsProvider
  defaultFor(string $namespace, string $key): mixed  // L21
  isSensitive(string $namespace, string $key): bool  // L27
```

### SettingsRegistrar

`Settings/Laravel/SettingsRegistrar.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Settings\Laravel\SettingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L23
  boot(Application $app): void  // L30
```

## Storage

### TenantStorage

`Storage/Contracts/TenantStorage.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Storage\Contracts\TenantStorage
  disk(): Filesystem  // L16
  ephemeralDisk(): Filesystem  // L18
  capabilities(): StorageCapabilities  // L20
  usageBytes(): int  // L22
  exportArchive(): ExportArchiveRef  // L24
```

### ScopedFilesystemFactory

`Storage/Laravel/ScopedFilesystemFactory.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Storage\Laravel\ScopedFilesystemFactory
  static create(Filesystem $filesystem, TenantContextResolver $contexts, string $accountId, string $root, bool $localPaths = true): Filesystem  // L17
```

### StorageRegistrar

`Storage/Laravel/StorageRegistrar.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Storage\Laravel\StorageRegistrar implements PackageRegistrar
  register(Application $app): void  // L23
  boot(Application $app): void  // L34
```

## Time

### LaravelClock

`Time/Laravel/LaravelClock.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Time\Laravel\LaravelClock implements ClockInterface
  __construct(private DateFactory $dates)  // L22
  now(): DateTimeImmutable  // L25
```

### SystemClock

`Time/Laravel/SystemClock.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Time\Laravel\SystemClock implements ClockInterface
  now(): DateTimeImmutable  // L18
```

### TimeRegistrar

`Time/Laravel/TimeRegistrar.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Time\Laravel\TimeRegistrar implements PackageRegistrar
  register(Application $app): void  // L20
  boot(Application $app): void  // L28
```

### FrozenClock

`Time/Testing/FrozenClock.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Time\Testing\FrozenClock implements ClockInterface
  __construct(private DateTimeImmutable $at)  // L17
  now(): DateTimeImmutable  // L20
  advance(DateInterval $by): void  // L25
```
