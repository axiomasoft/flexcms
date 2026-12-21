# axiomasoft/corex-operations · исходные типы и методы

`corex@84374d24600ddf9b76261a249f479024417a67a2` · `packages/operations/src/` · [Карта API](README.md) · [Применение в проекте](../README.md)

Пути относительно дерева репозитория в [срезе](../../../product-launch/synthesis/revisions.md). Число после пути указывает строку объявления. Это статическая выборка из `src/` по PHP-файлам. Она не доказывает разрешение Composer, регистрацию или исполнение. Проверять `use`, атрибуты, типы элементов коллекций и предусловия в указанном файле перед реализацией. Методы показаны по объявлениям, без развёртки наследования, магии и трейтов. Внутренние реализации нужны только для чтения и диагностики.

## Authorization

### ClientScopeAuthorizer

`Authorization/Contracts/ClientScopeAuthorizer.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Authorization\Contracts\ClientScopeAuthorizer
  allows(Operation $operation, RequestContext $context): bool  // L16
```

### OperationAuthorizer

`Authorization/Contracts/OperationAuthorizer.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Authorization\Contracts\OperationAuthorizer
  allows(Operation $operation, RequestContext $context): bool  // L16
```

### OperationFieldAuthorizer

`Authorization/Contracts/OperationFieldAuthorizer.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Authorization\Contracts\OperationFieldAuthorizer
  allowsRead(Operation $operation, RequestContext $context, string $path): bool  // L16
  allowsWrite(Operation $operation, RequestContext $context, string $path): bool  // L19
```

### OperationResourceAuthorizer

`Authorization/Contracts/OperationResourceAuthorizer.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Authorization\Contracts\OperationResourceAuthorizer
  authorize(OperationInvocation $invocation, ?StoredOperationOutcome $outcome = null): void  // L15
```

### PrincipalResolver

`Authorization/Contracts/PrincipalResolver.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Authorization\Contracts\PrincipalResolver
  resolve(Request $request): ?Principal  // L16
```

### ReplayAuthorizer

`Authorization/Contracts/ReplayAuthorizer.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Authorization\Contracts\ReplayAuthorizer
  authorize(OperationInvocation $invocation, StoredOperationOutcome $outcome, bool $replayed): StoredOperationOutcome  // L16
```

### DeclaredFieldAuthorizer

`Authorization/Laravel/DeclaredFieldAuthorizer.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Authorization\Laravel\DeclaredFieldAuthorizer implements OperationFieldAuthorizer
  allowsRead(Operation $operation, RequestContext $context, string $path): bool  // L18
  allowsWrite(Operation $operation, RequestContext $context, string $path): bool  // L24
  static firstForbiddenWrite(Operation $operation, RequestContext $context, OperationFieldAuthorizer $authorizer, array $input): ?string  // L30
  static prune(Operation $operation, RequestContext $context, OperationFieldAuthorizer $authorizer, array $data): array  // L50
```

## Bulk

### BulkDraftFactory

`Bulk/Contracts/BulkDraftFactory.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Bulk\Contracts\BulkDraftFactory
  create(OperationInvocation $invocation, DataScope $scope): BulkOperationDefinition  // L16
```

### BulkExecutor

`Bulk/Contracts/BulkExecutor.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Bulk\Contracts\BulkExecutor
  step(BulkContext $context, BulkStep $step): BulkStepResult  // L16
```

### BulkOperationStore

`Bulk/Contracts/BulkOperationStore.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Bulk\Contracts\BulkOperationStore
  submit(BulkOperationDefinition $definition): BulkOperation  // L16
  find(DataScope $scope, string $id): ?BulkOperation  // L18
  claim(DataScope $scope, string $worker): ?BulkOperation  // L20
  ownsClaim(DataScope $scope, BulkOperation $operation): bool  // L22
  save(BulkOperation $operation, string $leaseOwner, int $revision): bool  // L24
  cancel(DataScope $scope, string $id): BulkOperation  // L26
```

### BulkOwner

`Bulk/Contracts/BulkOwner.php:15` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Bulk\Contracts\BulkOwner
  admit(BulkContext $context): void  // L17
  result(BulkContext $context, BulkOwnerRef $ref): ?JsonDocument  // L19
  failures(BulkContext $context, BulkOwnerRef $ref, ?string $after, int $limit): ?BulkFailurePage  // L21
```

### BulkTargetResolver

`Bulk/Contracts/BulkTargetResolver.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Bulk\Contracts\BulkTargetResolver
  operationId(RequestContext $context, JsonDocument $input): string  // L15
```

### BulkBindingsRegistrar

`Bulk/Laravel/BulkBindingsRegistrar.php:35` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Bulk\Laravel\BulkBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L38
  boot(Application $app): void  // L102
```

### BulkHttpRegistrar

`Bulk/Laravel/BulkHttpRegistrar.php:19` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Bulk\Laravel\BulkHttpRegistrar implements PackageRegistrar
  register(Application $app): void  // L22
  boot(Application $app): void  // L25
  registerRoutes(Application $app): void  // L34
```

### BulkOperationDeclarations

`Bulk/Laravel/BulkOperationDeclarations.php:13` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Operations\Bulk\Laravel\BulkOperationDeclarations
  static all(): array  // L16
```

### BulkOptionsParser

`Bulk/Laravel/BulkOptionsParser.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Bulk\Laravel\BulkOptionsParser
  static fromArray(array $config): BulkOptions  // L17
```

### BulkRouteRegistrar

`Bulk/Laravel/BulkRouteRegistrar.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Bulk\Laravel\BulkRouteRegistrar
  __construct(private HttpOperationDispatcher $dispatcher)  // L17
  static register(Application $app): void  // L19
  submit(Request $request): JsonResponse  // L24
  show(Request $request, string $id): JsonResponse  // L29
  cancel(Request $request, string $id): JsonResponse  // L34
  result(Request $request, string $id): JsonResponse  // L39
  failures(Request $request, string $id): JsonResponse  // L44
```

### SubmitBulkOperation

`Bulk/Laravel/SubmitBulkOperation.php:35` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Operations\Bulk\Laravel\SubmitBulkOperation implements OperationAcceptance, OperationHandler
  __construct(private readonly Application $app, private readonly BulkOperationStore $store, private readonly ApiSchemaConnections $connections, private readonly BulkOptions $limits, private readonly ?string $secret, private readonly ReferenceAdmission $admission)  // L41
  prepare(OperationInvocation $invocation, DataScope $scope, string $key, Connection $connection): BulkOperationDefinition  // L51
  clear(OperationInvocation $invocation): void  // L88
  acceptance(RequestContext $context, array $result): ?AcceptedOperation  // L96
  release(OperationInvocation $invocation, AcceptedOperation $accepted): AcceptedOperation  // L110
  handle(RequestContext $context, array $input, array $parameters): array  // L130
```

## Cost

### BudgetExecution

`Cost/Contracts/BudgetExecution.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\Cost\Contracts\BudgetExecution
  invoke(OperationInvocation $invocation, Closure $effect): OperationResult  // L21
  invokeTransactional(OperationInvocation $invocation, Closure $effect, BudgetAttempt $attempt): BudgetInvocationResult  // L24
  recover(BudgetReceipt $receipt): void  // L26
```

### BudgetReservation

`Cost/Contracts/BudgetReservation.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Cost\Contracts\BudgetReservation
  settle(ActualCost $cost): void  // L14
  reject(): void  // L16
```

### DurableOperationBudget

`Cost/Contracts/DurableOperationBudget.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Cost\Contracts\DurableOperationBudget extends OperationBudget
  reserveAttempt(BudgetScope $scope, EstimatedCost $cost, string $reservationId): BudgetReservation  // L16
  recover(BudgetReceipt $receipt): void  // L18
```

### OperationBudget

`Cost/Contracts/OperationBudget.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Cost\Contracts\OperationBudget
  reserve(BudgetScope $scope, EstimatedCost $cost): BudgetReservation  // L15
```

### OperationCostEstimator

`Cost/Contracts/OperationCostEstimator.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Cost\Contracts\OperationCostEstimator
  estimate(Operation $operation, CostInput $input): EstimatedCost  // L16
```

### BudgetRateLimited

`Cost/Exceptions/BudgetRateLimited.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Cost\Exceptions\BudgetRateLimited extends TooManyRequestsHttpException implements DescribesError
  errorDescriptor(): ErrorDescriptor  // L18
```

### BudgetStoreUnavailable

`Cost/Exceptions/BudgetStoreUnavailable.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Cost\Exceptions\BudgetStoreUnavailable extends CodedException
  errorDescriptor(): ErrorDescriptor  // L17
```

### CostBindingsRegistrar

`Cost/Laravel/CostBindingsRegistrar.php:32` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Cost\Laravel\CostBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L35
  boot(Application $app): void  // L78
```

### CostOptionsParser

`Cost/Laravel/CostOptionsParser.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Cost\Laravel\CostOptionsParser
  static fromArray(array $config): CostOptions  // L18
```

## Definition

### OperationDefinitionValidator

`Definition/Contracts/OperationDefinitionValidator.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Definition\Contracts\OperationDefinitionValidator
  static validate(Api $api): void  // L15
  static validateRoutePair(Api $first, Api $second): void  // L20
  static assertJsonValue(mixed $value): void  // L25
```

### OperationRegistry

`Definition/Contracts/OperationRegistry.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\Definition\Contracts\OperationRegistry
  all(string $version): array  // L15
  match(string $version, string $method, string $path): array  // L18
```

### SchemaContributor

`Definition/Contracts/SchemaContributor.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Definition\Contracts\SchemaContributor
  response(Operation $operation): array  // L15
```

### Operation

`Definition/Data/Operation.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Definition\Data\Operation
  __construct(public string $module, public string $id, public string $version, public string $method, public string $path, public string $ability, public string $handler, public JsonDocument $requestSchema, public JsonDocument $responseSchema, public array $inputRules, public int $successStatus, public OperationMode $mode = OperationMode::Query, public array $requiredScopes = [], public IdempotencyRequirement $idempotency = IdempotencyRequirement::Forbidden, public ?array $readFields = null, public ?array $writeFields = null, public ?JsonDocument $pagination = null, public array $capabilities = [], public ?array $deprecation = null, public string $contractHash = '', public ?string $effectMode = null, public bool $executionSupported = true, public ?array $cost = null, public InputEnvelope $inputEnvelope = InputEnvelope::JsonObject)  // L24
```

### OperationFactory

`Definition/Laravel/OperationFactory.php:21` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Definition\Laravel\OperationFactory
  static fromDeclaration(Api $api, string $registryFingerprint = ''): Operation  // L23
```

### OperationFingerprint

`Definition/Laravel/OperationFingerprint.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Definition\Laravel\OperationFingerprint
  static request(OperationInvocation $invocation): string  // L18
  static scope(OperationInvocation $invocation, DataScope $scope): IdempotencyScope  // L32
```

### OperationPortBindings

`Definition/Laravel/OperationPortBindings.php:23` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Definition\Laravel\OperationPortBindings
  static register(Application $app): void  // L25
```

## Errors

### ErrorMapping

`Errors/Contracts/ErrorMapping.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\Errors\Contracts\ErrorMapping
  map(Throwable $error, bool $reportUnexpected = true): ApiError  // L16
```

### ResponseSerializer

`Errors/Contracts/ResponseSerializer.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Errors\Contracts\ResponseSerializer
  success(array $data, int $status, InvocationMetadata $metadata): JsonResponse  // L17
  error(ApiError $error, InvocationMetadata $metadata): JsonResponse  // L19
```

### OperationErrorBoundary

`Errors/Laravel/OperationErrorBoundary.php:21` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Operations\Errors\Laravel\OperationErrorBoundary
  __construct(private ResponseSerializer $serializer, private ErrorMapping $errors)  // L23
  handle(Request $request, Closure $next): mixed  // L28
```

### ProblemProjection

`Errors/Laravel/ProblemProjection.php:13` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Operations\Errors\Laravel\ProblemProjection
  __construct(private ProblemRegistry $problems)  // L15
  document(ApiError $error): array  // L18
```

## Idempotency

### IdempotencyStore

`Idempotency/Contracts/IdempotencyStore.php:14` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Idempotency\Contracts\IdempotencyStore
  begin(IdempotencyScope $scope, string $key, string $requestFingerprint, string $contractHash): IdempotencyAttempt  // L16
  takeover(IdempotencyAttempt $attempt): IdempotencyAttempt  // L24
  complete(IdempotencyAttempt $attempt, string $outcomeJson): void  // L26
  fail(IdempotencyAttempt $attempt, string $outcomeJson): void  // L28
  prune(): int  // L31
```

## Invocation

### ClientRequestContext

`Invocation/Contracts/ClientRequestContext.php:12` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Invocation\Contracts\ClientRequestContext extends RequestContext
  clientId(): string  // L14
```

### ContextResolver

`Invocation/Contracts/ContextResolver.php:15` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Invocation\Contracts\ContextResolver
  resolve(Request $request, Principal $principal, InvocationMetadata $metadata): RequestContext  // L18
```

### EffectiveCapabilities

`Invocation/Contracts/EffectiveCapabilities.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\Invocation\Contracts\EffectiveCapabilities
  fingerprint(): string  // L15
  effective(Request $request): array  // L18
```

### OperationAcceptance

`Invocation/Contracts/OperationAcceptance.php:13` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Invocation\Contracts\OperationAcceptance
  acceptance(RequestContext $context, array $result): ?AcceptedOperation  // L16
```

### OperationInputAdmission

`Invocation/Contracts/OperationInputAdmission.php:12` · `kind: SpiKind::Call, since: '2.0.0'`

```php
interface CoreX\Operations\Invocation\Contracts\OperationInputAdmission
  assertInput(OperationInvocation $invocation): void  // L15
```

### OperationInvoker

`Invocation/Contracts/OperationInvoker.php:12` · `проверить атрибуты в исходнике`

```php
interface CoreX\Operations\Invocation\Contracts\OperationInvoker
  invoke(OperationInvocation $invocation): OperationResult  // L14
```

### RequestContextProvider

`Invocation/Contracts/RequestContextProvider.php:13` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Invocation\Contracts\RequestContextProvider
  current(): RequestContext  // L15
```

### TransactionalOperationInvoker

`Invocation/Contracts/TransactionalOperationInvoker.php:14` · `kind: SpiKind::Call, since: '2.0.0'`

```php
interface CoreX\Operations\Invocation\Contracts\TransactionalOperationInvoker
  invokeTransactional(OperationInvocation $invocation, BudgetAttempt $attempt): BudgetInvocationResult  // L16
```

### AuthenticatedOperationContext

`Invocation/Laravel/AuthenticatedOperationContext.php:20` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Operations\Invocation\Laravel\AuthenticatedOperationContext
  __construct(private PrincipalResolver $principals, private ContextResolver $contexts)  // L22
  resolve(Request $request, InvocationMetadata $metadata): ClientRequestContext  // L25
  static forOperation(ClientRequestContext $context, Operation $operation): ClientRequestContext  // L40
```

### InvocationMetadataFactory

`Invocation/Laravel/InvocationMetadataFactory.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Invocation\Laravel\InvocationMetadataFactory
  static fromRequest(Request $request, string $version): InvocationMetadata  // L16
```

### ResolvedContexts

`Invocation/Laravel/ResolvedContexts.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Invocation\Laravel\ResolvedContexts
  static make(TenantContext $tenantContext, Principal $authenticatedPrincipal, InvocationMetadata $requestMetadata): RequestContext  // L19
```

## Laravel

### ApiSchemaBindingsRegistrar

`Laravel/ApiSchemaBindingsRegistrar.php:17` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\ApiSchemaBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L20
  boot(Application $app): void  // L29
```

### ApiSchemaConnections

`Laravel/ApiSchemaConnections.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\ApiSchemaConnections
  static fromSchema(mixed $schema, DatabaseManager $database): self  // L21
  __construct(private Connection $budget, private string $budgetDriver, private string $budgetDatabase, private Connection $tenant, private string $tenantDriver, private string $tenantDatabase)  // L40
  budget(): Connection  // L56
  tenant(): Connection  // L61
```

### HttpOperationDispatcher

`Laravel/Contracts/HttpOperationDispatcher.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\Laravel\Contracts\HttpOperationDispatcher
  dispatch(Request $request, string $version, string $path): JsonResponse  // L16
```

### HttpRegistrar

`Laravel/HttpRegistrar.php:31` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\HttpRegistrar implements PackageRegistrar
  register(Application $app): void  // L34
  boot(Application $app): void  // L49
```

### IdempotencyRegistrar

`Laravel/IdempotencyRegistrar.php:36` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\IdempotencyRegistrar implements PackageRegistrar
  register(Application $app): void  // L39
  boot(Application $app): void  // L68
```

### IdempotencyStoreFactory

`Laravel/IdempotencyStoreFactory.php:22` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\IdempotencyStoreFactory
  make(Application $app): IdempotencyStore  // L24
```

### InvocationFixtures

`Laravel/InvocationFixtures.php:31` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\InvocationFixtures
  static declaredCosts(): OperationCostEstimator  // L33
  static sqlBudget(Connection $connection, ClockInterface $clock, SecretRef $scopeHmacSecret, int $capacity = 100, int $restoreRate = 10): OperationBudget  // L38
  static costInvoker(ModuleRegistry $modules, ClientScopeAuthorizer $clientScopes, OperationAuthorizer $authorizer, OperationFieldAuthorizer $fields, Container $container, OperationBudget $budget, string $installationId, Closure $costInput, Closure $clientId): OperationInvoker  // L47
```

### OperationsBindingsRegistrar

`Laravel/OperationsBindingsRegistrar.php:44` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\OperationsBindingsRegistrar implements PackageRegistrar
  register(Application $app): void  // L47
  boot(Application $app): void  // L78
```

### PaginationRegistrar

`Laravel/PaginationRegistrar.php:24` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\PaginationRegistrar implements PackageRegistrar
  register(Application $app): void  // L27
  boot(Application $app): void  // L42
```

### ApiOptions

`Laravel/Support/ApiOptions.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Laravel\Support\ApiOptions
  __construct(public bool $requirePhysicalTenancy, public bool $routesEnabled, public string $routePrefix, public array $routeMiddleware, public array $versions, public string $defaultMajor, public string $product, public string $build, public int $idempotencyRetentionSeconds, public int $idempotencyLeaseSeconds, public int $cursorTtlSeconds, public string $cursorKeyId, public array $cursorKeyring, public string $discovery, public array $capabilities)  // L26
  static fromArray(array $config): self  // L45
  publicProjection(): array  // L118
  publicBaseUri(): string  // L142
  defaultVersion(): ApiVersion  // L147
```

## Metadata

### EntityMetadata

`Metadata/Contracts/EntityMetadata.php:14` · `kind: SpiKind::Implement, since: '2.0.0'`

```php
interface CoreX\Operations\Metadata\Contracts\EntityMetadata
  describe(DataScope $scope, EntityHandle $entity): MetadataView  // L16
```

### MetadataOperation

`Metadata/Contracts/MetadataOperation.php:13` · `проверить атрибуты в исходнике`

```php
interface CoreX\Operations\Metadata\Contracts\MetadataOperation extends OperationHandler
  describe(RequestContext $context, array $parameters): MetadataView  // L16
```

### MetadataOperationDeclarations

`Metadata/Laravel/MetadataOperationDeclarations.php:13` · `kind: SpiKind::Call, since: '2.0.0'`

```php
class CoreX\Operations\Metadata\Laravel\MetadataOperationDeclarations
  static all(): array  // L16
```

## OpenApi

### ContractSnapshotSection

`OpenApi/Contracts/ContractSnapshotSection.php:12` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\OpenApi\Contracts\ContractSnapshotSection
  file(): string  // L14
  document(string $major): array  // L17
```

### OpenApiDocuments

`OpenApi/Contracts/OpenApiDocuments.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\OpenApi\Contracts\OpenApiDocuments
  document(string $version, string $serverUrl = ''): array  // L19
```

## Пакет

### OperationsServiceProvider

`OperationsServiceProvider.php:32` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\OperationsServiceProvider extends ServiceProvider
  register(): void  // L46
  boot(): void  // L59
```

## Pagination

### CursorCodec

`Pagination/Contracts/CursorCodec.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\Pagination\Contracts\CursorCodec
  encode(OrderingRegistry $registry, string $accountId, ?string $workspaceId, string $apiMajor, string $operationId, array $filters, array $fields, string $orderingId, array $values): string  // L19
  decode(string $cursor, OrderingRegistry $registry, string $accountId, ?string $workspaceId, string $apiMajor, string $operationId, array $filters, array $fields, string $orderingId): CursorPosition  // L25
```

### CursorKeyring

`Pagination/Contracts/CursorKeyring.php:17` · `kind: SpiKind::Implement, since: '1.0'`

```php
interface CoreX\Operations\Pagination\Contracts\CursorKeyring
  currentKeyId(): string  // L19
  ttlSeconds(): int  // L21
  verifyingSecret(string $keyId): ?string  // L23
```

### OrderingRegistry

`Pagination/Contracts/OrderingRegistry.php:11` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\Pagination\Contracts\OrderingRegistry
  find(string $ordering): ?array  // L16
  canonicalBytes(): string  // L18
```

### CursorPageBuilder

`Pagination/Laravel/CursorPageBuilder.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Pagination\Laravel\CursorPageBuilder
  static assemble(array $items, ?array $nextValues, CursorCodec $codec, OrderingRegistry $registry, string $accountId, ?string $workspaceId, string $apiMajor, string $operationId, array $filters, array $fields, string $orderingId): CursorPage  // L23
```

### OrderingFactory

`Pagination/Laravel/OrderingFactory.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Pagination\Laravel\OrderingFactory
  static fromOperations(array $operations): OrderingRegistry  // L16
```

## Testing

### BrokenHandler

`Testing/BrokenHandler.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\BrokenHandler implements OperationHandler
  handle(RequestContext $context, array $input, array $parameters): array  // L16
```

### CatalogueModuleFixture

`Testing/CatalogueModuleFixture.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\CatalogueModuleFixture implements ModuleRegistry
  __construct(public CompiledRegistry $registry)  // L27
  all(): array  // L29
  get(string $name): CompiledModule  // L41
  active(ContextScopeInterface $ctx): array  // L46
  isActive(string $name, ContextScopeInterface $ctx): bool  // L51
  compiled(): CompiledRegistry  // L59
  bumpEpoch(): void  // L64
```

### ContextFixture

`Testing/ContextFixture.php:18` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\ContextFixture implements TenancyManager, TenantContextResolver
  current(): TenantContext  // L22
  context(): ?TenantContext  // L27
  initialized(): bool  // L32
  initialize(AccountRef $account): void  // L37
  setWorkspace(?WorkspaceRef $workspace): void  // L42
  end(): void  // L47
  runFor(AccountRef $account, ?WorkspaceRef $workspace, Closure $callback): mixed  // L52
```

### HttpDependentHandler

`Testing/HttpDependentHandler.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\HttpDependentHandler implements OperationHandler
  __construct(private RequestContextProvider $contexts)  // L16
  handle(RequestContext $context, array $input, array $parameters): array  // L18
```

### IdentityFixture

`Testing/IdentityFixture.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\IdentityFixture implements Principal, PrincipalResolver
  principalType(): PrincipalType  // L19
  principalId(): string  // L24
  resolve(Request $request): ?Principal  // L29
```

### LoadContourModule

`Testing/LoadContourModule.php:15` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\LoadContourModule implements OperationHandler
  static registry(): CompiledRegistry  // L19
  handle(RequestContext $context, array $input, array $parameters): array  // L61
```

### ModuleFixture

`Testing/ModuleFixture.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\ModuleFixture implements ModuleRegistry
  __construct(public CompiledRegistry $registry)  // L23
  all(): array  // L25
  get(string $name): CompiledModule  // L30
  active(ContextScopeInterface $ctx): array  // L35
  isActive(string $name, ContextScopeInterface $ctx): bool  // L40
  compiled(): CompiledRegistry  // L47
```

### MutatingHandler

`Testing/MutatingHandler.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\MutatingHandler implements OperationHandler
  __construct(private readonly ConnectionResolverInterface $connections, private readonly ClockInterface $clock)  // L20
  handle(RequestContext $context, array $input, array $parameters): array  // L25
```

### NoteHandler

`Testing/NoteHandler.php:20` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\NoteHandler implements OperationHandler
  handle(RequestContext $context, array $input, array $parameters): array  // L24
```

### OutputMismatchHandler

`Testing/OutputMismatchHandler.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\OutputMismatchHandler implements OperationHandler
  handle(RequestContext $context, array $input, array $parameters): array  // L15
```

### ProviderKeyHandler

`Testing/ProviderKeyHandler.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\ProviderKeyHandler implements OperationHandler
  handle(RequestContext $context, array $input, array $parameters): array  // L18
```

### StubOperationHandler

`Testing/StubOperationHandler.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\StubOperationHandler implements OperationHandler
  handle(RequestContext $context, array $input, array $parameters): array  // L15
```

### StubToolHandler

`Testing/StubToolHandler.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Testing\StubToolHandler implements OperationHandler
  handle(RequestContext $context, array $input, array $parameters): array  // L15
```

## Validation

### JsonCanonical

`Validation/Laravel/JsonCanonical.php:14` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Validation\Laravel\JsonCanonical
  static assertWellFormed(string $json): void  // L20
  static decode(string $json): array|string|int|float|bool|null  // L28
  static decodeObject(string $json): ?array  // L50
  static encode(mixed $value): string  // L65
```

### JsonObjectFactory

`Validation/Laravel/JsonObjectFactory.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Validation\Laravel\JsonObjectFactory
  static fromArray(array $value): JsonObject  // L17
  static fromSchemaArray(array $schema): JsonObject  // L29
```

### JsonValueFactory

`Validation/Laravel/JsonValueFactory.php:12` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Validation\Laravel\JsonValueFactory
  static fromDecoded(mixed $value): JsonValue  // L14
```

### SchemaBudget

`Validation/Laravel/SchemaBudget.php:13` · `kind: SpiKind::Call, since: '1.0'`

```php
class CoreX\Operations\Validation\Laravel\SchemaBudget
  static admit(array $schema, string $rawJson): array  // L19
  static assertPayload(string $rawJson, mixed $decoded): void  // L43
```

## Versioning

### ApiProfiles

`Versioning/Contracts/ApiProfiles.php:16` · `kind: SpiKind::Call, since: '1.0'`

```php
interface CoreX\Operations\Versioning\Contracts\ApiProfiles
  make(CompiledRegistry $registry, ApiOptions $options): ApiProfile  // L18
  effective(ApiProfile $profile, array $moduleAvailable, ?array $knownIds = null, array $deniedIds = []): array  // L28
```
