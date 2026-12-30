<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Operations;

use Closure;
use FlexCMS\Access\Enums\PrincipalKind;
use FlexCMS\Access\Principal as AccessPrincipal;
use FlexCMS\Foundation\Context\Contracts\Principal;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Foundation\Context\ScopeDimension;
use FlexCMS\Foundation\Data\Data\JsonDocument;
use FlexCMS\Foundation\Data\Laravel\JsonDocuments;
use FlexCMS\Foundation\Invocation\Contracts\OperationHandler;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Foundation\Invocation\Data\InvocationMetadata;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Scope\SchemaSearchPath;
use FlexCMS\Kernel\Scope\ScopeContext;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Operations\Bus\BusInTransactionGuard;
use FlexCMS\Operations\Bus\BusTransport;
use FlexCMS\Operations\Bus\CompiledTopologyRouteResolver;
use FlexCMS\Operations\Bus\LocalBusTransport;
use FlexCMS\Operations\Bus\OperationBusInvokerAdapter;
use FlexCMS\Operations\Bus\WireBusTransport;
use FlexCMS\Operations\Definition\Contracts\OperationRegistry;
use FlexCMS\Operations\Definition\Data\Operation;
use FlexCMS\Operations\Definition\Enums\OperationMode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Exceptions\BusInTransactionException;
use FlexCMS\Operations\Exceptions\TopologyRouteUnavailableException;
use FlexCMS\Operations\Idempotency\Enums\IdempotencyRequirement;
use FlexCMS\Operations\Invocation\Contracts\OperationInvoker;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use FlexCMS\Operations\Invocation\Data\OperationResult;
use FlexCMS\Operations\Laravel\OperationBusRegistrar;
use FlexCMS\Operations\OperationBus;
use FlexCMS\Operations\Validation\Data\JsonObject;
use FlexCMS\Operations\Validation\Data\SchemaHandle;
use FlexCMS\Operations\Validation\Data\SchemaValidation;
use FlexCMS\Runtime\Bootstrap\OperationRuntimeBindings;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Operations\OperationPipeline;
use FlexCMS\Runtime\Operations\PipelineHooks;
use FlexCMS\Sdk\Attributes\AllowInTransaction;
use FlexCMS\Tools\Contracts\ToolExecutionGuard;
use FlexCMS\Tools\Contracts\ToolPolicy;
use FlexCMS\Tools\Contracts\ToolSchemaValidator;
use FlexCMS\Tools\Data\ToolCall;
use FlexCMS\Tools\Data\ToolDescriptor;
use FlexCMS\Tools\Data\ToolResult;
use FlexCMS\Tools\Internal\GuardedToolInvoker;
use FlexCMS\Tools\Internal\ToolDescriptorFactory;
use FlexCMS\Wire\Client\WireClient;
use FlexCMS\Wire\Signing\KeyRingInterface;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\Signing\WireKey;
use FlexCMS\Wire\Testing\ContractDouble;
use FlexCMS\Wire\Testing\DoubleServer;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireProtocol;
use Illuminate\Config\Repository as ConfigRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Application;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Compiler\CompiledRegistry;
use Packman\Modules\Data\Extenders\Api;
use PDO;
use PHPUnit\Framework\TestCase;
use Tenant\Enums\IsolationMode;

final class TestStandardHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        return ['ok' => true];
    }
}

#[AllowInTransaction(reason: 'Allowed local mutation inside TX')]
final class TestAllowInTxHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        return ['ok' => true];
    }
}

final class OperationBusTest extends TestCase
{
    public function test_bus_in_transaction_rejected_in_classic_and_wire_with_route(): void
    {
        $inTx = true;
        $conn = self::createStub(ConnectionInterface::class);
        $conn->method('transactionLevel')->willReturnCallback(static function () use (&$inTx): int {
            /** @var bool $inTx */
            return $inTx ? 1 : 0;
        });

        $localStub = self::createStub(BusTransport::class);
        $localStub->method('dispatch')->willReturn(new OperationResult(JsonDocuments::capture(['transport' => 'local'])));
        $wireStub = self::createStub(BusTransport::class);
        $wireStub->method('dispatch')->willReturn(new OperationResult(JsonDocuments::capture(['transport' => 'wire'])));

        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver([
                'content.save' => 'local',
                'content.read' => 'local',
                'content.tx_ok' => 'local',
                'leads.submit' => 'wire:lead-svc',
            ]),
            localTransport: $localStub,
            wireTransport: $wireStub,
            transactionGuard: new BusInTransactionGuard(static fn (): array => [$conn], 'classic'),
        );

        $exec = self::execContext();

        // 1. Mutating local op inside TX in classic MUST fail with bus_in_transaction (409).
        try {
            $bus->dispatch(self::invocation('content.save', OperationMode::Command), $exec);
            self::fail('Expected BusInTransactionException for mutating local op inside TX.');
        } catch (BusInTransactionException $e) {
            self::assertSame('bus_in_transaction', $e->errorCode);
            self::assertSame(409, $e->status);
            self::assertSame('local', $e->route);
            self::assertSame('classic', $e->topology);
        }

        // 2. wire:* op inside TX MUST fail with bus_in_transaction (409) carrying route.
        try {
            $bus->dispatch(self::invocation('leads.submit', OperationMode::Command), $exec);
            self::fail('Expected BusInTransactionException for wire op inside TX.');
        } catch (BusInTransactionException $e) {
            self::assertSame('bus_in_transaction', $e->errorCode);
            self::assertSame(409, $e->status);
            self::assertSame('wire:lead-svc', $e->route);
        }

        // 3. Read-only local query IS allowed inside TX.
        $readRes = $bus->dispatch(self::invocation('content.read', OperationMode::Query), $exec);
        self::assertSame(['transport' => 'local'], JsonDocuments::array($readRes->data));

        // 4. #[AllowInTransaction] local mutation IS allowed inside TX.
        $txOkRes = $bus->dispatch(self::invocation('content.tx_ok', OperationMode::Command, TestAllowInTxHandler::class), $exec);
        self::assertSame(['transport' => 'local'], JsonDocuments::array($txOkRes->data));

        // 5. Unknown route returns 503 topology_route_unavailable.
        $inTx = false;
        try {
            $bus->dispatch(self::invocation('unknown.op', OperationMode::Query), $exec);
            self::fail('Expected TopologyRouteUnavailableException.');
        } catch (TopologyRouteUnavailableException $e) {
            self::assertSame('topology_route_unavailable', $e->errorCode);
            self::assertSame(503, $e->status);
        }
    }

    public function test_mcp_guarded_tool_invoker_routes_through_operation_bus_to_wire(): void
    {
        $headersClient = new WireHeaderConfig('X-Flex', 'cms', ['cms', 'lead-svc'], 'lead-svc');
        $headersServer = new WireHeaderConfig('X-Flex', 'lead-svc', ['cms', 'lead-svc'], 'lead-svc');
        $key = new WireKey('k1', str_repeat('k', 32));
        $keys = new readonly class($key) implements KeyRingInterface
        {
            public function __construct(private WireKey $key) {}

            public function signingKey(string $issuerCell): WireKey
            {
                return $this->key;
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === $this->key->id ? $this->key : null;
            }
        };
        $nowMs = (int) floor(microtime(true) * 1000);
        $protoClient = new WireProtocol($headersClient, $keys, static fn (): int => $nowMs);
        $protoServer = new WireProtocol($headersServer, $keys, static fn (): int => $nowMs);
        $wireOp = new WireOperation('leads.submit', 'POST', '/internal/v1/leads', true, true);
        $server = new DoubleServer($protoServer, $wireOp);
        $transport = new ContractDouble($server);
        $wireClient = new WireClient($protoClient, $transport, static fn (): array => []);
        $wireContextFactory = static fn (ExecutionContext $exec, string $targetAppSlug): WireContext => WireContext::fromClaims([
            'issuer_cell' => 'cms',
            'audience_cell' => $targetAppSlug,
            'account_id' => $exec->tenantId,
            'incarnation' => str_repeat('a', 128),
            'scope_id' => null,
            'scope_mode' => ScopeMode::System->value,
            'actor_id' => $exec->tenantId,
            'active_role_id' => null,
            'active_role_slug' => null,
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issued_at_unix_ms' => $nowMs,
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $headersClient, true);

        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver(['leads.submit' => 'wire:lead-svc']),
            localTransport: new LocalBusTransport(self::createStub(OperationInvoker::class)),
            wireTransport: new WireBusTransport($wireClient, $headersClient, $wireContextFactory),
        );
        $adapter = new OperationBusInvokerAdapter($bus);

        $op = self::invocation('leads.submit', OperationMode::Command)->operation;
        $api = Api::exposeTool(
            operationId: 'leads.submit',
            operationVersion: 'v2',
            code: 'leads.submit',
            toolVersion: 'v1',
            sideEffect: 'write',
            idempotency: 'optional',
            argumentSchema: ['type' => 'object'],
            resultSchema: ['type' => 'object'],
        );
        $api->declaringModule = 'flexcms/leads';
        $tool = ToolDescriptorFactory::fromDeclaration($api);

        $compiled = new CompiledRegistry(
            entities: [],
            entityFields: [],
            permissions: [],
            api: [$api],
            filament: [],
            menu: [],
            routes: [],
            workflow: [],
        );
        $modules = self::createStub(ModuleRegistry::class);
        $modules->method('compiled')->willReturn($compiled);
        $modules->method('isActive')->willReturn(true);

        $policy = self::createStub(ToolPolicy::class);
        $policy->method('invoke')->willReturn(true);

        $schemas = self::createStub(ToolSchemaValidator::class);
        $schemas->method('admit')->willReturn(new SchemaHandle(str_repeat('a', 64), 'tool-schema/1', []));
        $schemas->method('validate')->willReturn(new SchemaValidation(true, []));

        $guard = new class implements ToolExecutionGuard
        {
            public function execute(ToolDescriptor $tool, RequestContext $context, ToolCall $call, Closure $effect): ToolResult
            {
                return $effect();
            }
        };

        $opRegistry = self::createStub(OperationRegistry::class);
        $opRegistry->method('all')->willReturn([$op]);
        $container = new Container;
        $container->instance(OperationRegistry::class, $opRegistry);

        $invoker = new GuardedToolInvoker($modules, $policy, $schemas, $guard, $container, $adapter);
        $result = $invoker->invoke(
            self::requestContext(AccessPrincipal::staff(UuidV7::generate(), UuidV7::generate())),
            new ToolCall(
                code: 'leads.submit',
                toolVersion: 'v1',
                expectedContractHash: $tool->contractHash,
                arguments: new JsonObject('{}'),
                requestId: UuidV7::generate(),
                operationKey: 'idem-mcp-wire-1',
            ),
        );

        self::assertCount(1, $transport->calls, 'Tool outcome='.$result->outcome->value.' error='.($result->errorCode ?? 'none'));
        self::assertNotNull($transport->calls[0]['request']->header($headersClient->context()));
        self::assertSame('committed', $result->outcome->value);
    }

    public function test_modular_box_operation_pipeline_switches_role_strictly_first_in_tx1(): void
    {
        $statements = [];
        $txLevel = 0;

        $pdo = self::createStub(PDO::class);
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$txLevel): bool {
            /** @var int $txLevel */
            return $txLevel > 0;
        });

        $conn = self::createStub(Connection::class);
        $conn->method('getPdo')->willReturn($pdo);
        $conn->method('getRawPdo')->willReturn($pdo);
        $conn->method('transactionLevel')->willReturnCallback(static function () use (&$txLevel): int {
            /** @var int $txLevel */
            return $txLevel;
        });
        $conn->method('beginTransaction')->willReturnCallback(static function () use (&$txLevel): void {
            $txLevel++;
        });
        $conn->method('commit')->willReturnCallback(static function () use (&$txLevel): void {
            $txLevel--;
        });
        $conn->method('rollBack')->willReturnCallback(static function () use (&$txLevel): void {
            $txLevel = max(0, $txLevel - 1);
        });
        $conn->method('selectOne')->willReturn((object) ['binding_ok' => true, 'backend_pid' => 42]);
        $conn->method('statement')->willReturnCallback(static function (string $sql) use (&$statements, &$txLevel): bool {
            /** @var int $txLevel */
            $statements[] = ['txLevel' => $txLevel, 'sql' => $sql];

            return true;
        });

        $inner = self::createStub(OperationInvoker::class);
        $inner->method('invoke')->willReturnCallback(static function () use (&$statements, &$txLevel): OperationResult {
            /** @var int $txLevel */
            $statements[] = ['txLevel' => $txLevel, 'sql' => 'HANDLER_EXECUTE'];

            return new OperationResult(JsonDocuments::capture(['ok' => true]));
        });

        $noop = static function (): void {};
        $scope = new ScopeContext(
            gucPrefix: 'app',
            accountId: UuidV7::generate(),
            incarnation: str_repeat('a', 128),
            scopeId: null,
            scopeMode: ScopeMode::System,
            visibleScopeIds: [],
            actorId: UuidV7::generate(),
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['public']),
            statementTimeoutMs: 1000,
        );
        $hooks = new PipelineHooks(
            schemaValidatorFn: $noop,
            scopeResolverFn: static fn (): ScopeContext => $scope,
            tariffGateFn: $noop,
            permissionGateFn: $noop,
            flsWriteGuardFn: $noop,
            confirmationGateFn: $noop,
            rateLimiterFn: $noop,
            epochFenceVerifierFn: $noop,
            idempotencyFenceFn: static fn (): null => null,
            idempotencyStoreFn: $noop,
            inputHydratorFn: static fn (): object => (object) [],
            handlerResolverFn: static fn (): object => (object) [],
            flsReadProjectorFn: static fn (ScopeContext $s, mixed $spec, array $payload): array => $payload,
            dirtySetSignalerFn: $noop,
        );

        $pipeline = new OperationPipeline(
            hooks: $hooks,
            connection: $conn,
            topology: RuntimeTopology::ModularBox,
        );

        $res = $pipeline->executeInvoker(
            invoker: $inner,
            invocation: self::invocation('cms.page.save', OperationMode::Command),
            scope: $scope,
            nestedLocalHop: false,
            moduleRolePrefix: 'cms_content',
        );

        self::assertSame(['ok' => true], JsonDocuments::array($res->data));
        self::assertCount(2, $statements);
        self::assertSame(['txLevel' => 1, 'sql' => 'SET LOCAL ROLE "cms_content_runtime"'], $statements[0]);
        self::assertSame(['txLevel' => 1, 'sql' => 'HANDLER_EXECUTE'], $statements[1]);
    }

    public function test_ai_agent_blocked_across_local_and_wire(): void
    {
        $local = self::createStub(BusTransport::class);
        $wire = self::createStub(BusTransport::class);
        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver(['cms.release.publish' => 'wire:pub-svc']),
            localTransport: $local,
            wireTransport: $wire,
        );

        $aiPrincipal = AccessPrincipal::aiAgent(
            id: UuidV7::generate(),
            agentClientId: 'bot-1',
            delegatingUserId: UuidV7::generate(),
            tenantId: UuidV7::generate(),
        );
        self::assertSame(PrincipalKind::AiAgent, $aiPrincipal->kind);

        $this->expectException(ApiError::class);
        $bus->dispatch(
            self::invocation('cms.release.publish', OperationMode::Command, principal: $aiPrincipal),
            self::execContext(),
        );
    }

    public function test_operation_bus_resolves_from_container_before_operation_invoker(): void
    {
        $inner = self::createStub(OperationInvoker::class);
        $inner->method('invoke')->willReturn(new OperationResult(JsonDocuments::capture(['source' => 'stub'])));

        // Order 1: resolve OperationBus BEFORE OperationInvoker.
        $app1 = new Application(dirname(__DIR__, 4));
        $app1->instance('config', new ConfigRepository(['topology' => ['mode' => 'classic']]));
        $app1->bind(OperationInvoker::class, static fn (): OperationInvoker => $inner);
        (new OperationBusRegistrar)->register($app1);

        $bus1 = $app1->make(OperationBus::class);
        $dispatchRes = $bus1->dispatch(self::invocation('content.read', OperationMode::Query), self::execContext());
        self::assertSame(['source' => 'stub'], JsonDocuments::array($dispatchRes->data));

        $invoker1 = $app1->make(OperationInvoker::class);
        self::assertInstanceOf(OperationBusInvokerAdapter::class, $invoker1);
        self::assertSame($bus1, $invoker1->bus());
        $invokeRes = $invoker1->invoke(self::invocation('content.read', OperationMode::Query));
        self::assertSame(['source' => 'stub'], JsonDocuments::array($invokeRes->data));

        // Order 2: resolve OperationInvoker BEFORE OperationBus.
        $app2 = new Application(dirname(__DIR__, 4));
        $app2->instance('config', new ConfigRepository(['topology' => ['mode' => 'classic']]));
        $app2->bind(OperationInvoker::class, static fn (): OperationInvoker => $inner);
        (new OperationBusRegistrar)->register($app2);

        $invoker2 = $app2->make(OperationInvoker::class);
        self::assertInstanceOf(OperationBusInvokerAdapter::class, $invoker2);
        $bus2 = $app2->make(OperationBus::class);
        self::assertSame($invoker2->bus(), $bus2);
        $invokeRes2 = $invoker2->invoke(self::invocation('content.read', OperationMode::Query));
        self::assertSame(['source' => 'stub'], JsonDocuments::array($invokeRes2->data));
    }

    public function test_operation_runtime_bindings_passes_modular_box_topology_to_operation_pipeline(): void
    {
        $statements = [];
        $txLevel = 0;

        $pdo = self::createStub(PDO::class);
        $pdo->method('inTransaction')->willReturnCallback(static function () use (&$txLevel): bool {
            /** @var int $txLevel */
            return $txLevel > 0;
        });

        $conn = self::createStub(Connection::class);
        $conn->method('getPdo')->willReturn($pdo);
        $conn->method('getRawPdo')->willReturn($pdo);
        $conn->method('transactionLevel')->willReturnCallback(static function () use (&$txLevel): int {
            /** @var int $txLevel */
            return $txLevel;
        });
        $conn->method('beginTransaction')->willReturnCallback(static function () use (&$txLevel): void {
            $txLevel++;
        });
        $conn->method('commit')->willReturnCallback(static function () use (&$txLevel): void {
            $txLevel--;
        });
        $conn->method('rollBack')->willReturnCallback(static function () use (&$txLevel): void {
            $txLevel = max(0, $txLevel - 1);
        });
        $conn->method('selectOne')->willReturn((object) ['binding_ok' => true, 'backend_pid' => 42]);
        $conn->method('statement')->willReturnCallback(static function (string $sql) use (&$statements, &$txLevel): bool {
            /** @var int $txLevel */
            $statements[] = ['txLevel' => $txLevel, 'sql' => $sql];

            return true;
        });

        $inner = self::createStub(OperationInvoker::class);
        $inner->method('invoke')->willReturnCallback(static function () use (&$statements, &$txLevel): OperationResult {
            /** @var int $txLevel */
            $statements[] = ['txLevel' => $txLevel, 'sql' => 'HANDLER_EXECUTE'];

            return new OperationResult(JsonDocuments::capture(['ok' => true]));
        });

        $dbManager = self::createStub(DatabaseManager::class);
        $dbManager->method('connection')->willReturn($conn);

        $noop = static function (): void {};
        $scope = new ScopeContext(
            gucPrefix: 'app',
            accountId: UuidV7::generate(),
            incarnation: str_repeat('a', 128),
            scopeId: null,
            scopeMode: ScopeMode::System,
            visibleScopeIds: [],
            actorId: UuidV7::generate(),
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['public']),
            statementTimeoutMs: 1000,
        );
        $hooks = new PipelineHooks(
            schemaValidatorFn: $noop,
            scopeResolverFn: static fn (): ScopeContext => $scope,
            tariffGateFn: $noop,
            permissionGateFn: $noop,
            flsWriteGuardFn: $noop,
            confirmationGateFn: $noop,
            rateLimiterFn: $noop,
            epochFenceVerifierFn: $noop,
            idempotencyFenceFn: static fn (): null => null,
            idempotencyStoreFn: $noop,
            inputHydratorFn: static fn (): object => (object) [],
            handlerResolverFn: static fn (): object => (object) [],
            flsReadProjectorFn: static fn (ScopeContext $s, mixed $spec, array $payload): array => $payload,
            dirtySetSignalerFn: $noop,
        );

        $app = new Application(dirname(__DIR__, 4));
        $app->instance('config', new ConfigRepository(['runtime' => ['topology' => 'modular-box']]));
        $app->instance('db', $dbManager);
        $app->instance(DatabaseManager::class, $dbManager);
        $app->instance(PipelineHooks::class, $hooks);
        OperationRuntimeBindings::register($app);

        $pipeline = $app->make(OperationPipeline::class);
        $res = $pipeline->executeInvoker(
            invoker: $inner,
            invocation: self::invocation('cms.page.save', OperationMode::Command),
            scope: $scope,
            nestedLocalHop: false,
            moduleRolePrefix: 'cms_content',
        );

        self::assertSame(['ok' => true], JsonDocuments::array($res->data));
        self::assertCount(2, $statements);
        self::assertSame(['txLevel' => 1, 'sql' => 'SET LOCAL ROLE "cms_content_runtime"'], $statements[0]);
        self::assertSame(['txLevel' => 1, 'sql' => 'HANDLER_EXECUTE'], $statements[1]);
    }

    private static function execContext(): ExecutionContext
    {
        $tenant = UuidV7::generate();

        return new ExecutionContext(
            installationId: UuidV7::generate(),
            tenantId: $tenant,
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension($tenant, 'site', UuidV7::generate()),
            locale: 'en',
            channel: 'api',
            restoreEpoch: str_repeat('a', 64),
            appId: UuidV7::generate(),
        );
    }

    /** @param class-string<OperationHandler> $handler */
    private static function invocation(
        string $operationId,
        OperationMode $mode,
        string $handler = TestStandardHandler::class,
        ?Principal $principal = null,
    ): OperationInvocation {
        $op = new Operation(
            module: 'flexcms/leads',
            id: $operationId,
            version: 'v2',
            method: $mode === OperationMode::Query ? 'GET' : 'POST',
            path: '/leads',
            ability: $operationId,
            handler: $handler,
            requestSchema: new JsonDocument('{"type":"object"}'),
            responseSchema: new JsonDocument('{"type":"object"}'),
            inputRules: [],
            successStatus: 200,
            mode: $mode,
            idempotency: IdempotencyRequirement::Optional,
        );

        return new OperationInvocation(
            operation: $op,
            context: self::requestContext($principal ?? AccessPrincipal::staff(UuidV7::generate(), UuidV7::generate())),
            input: JsonDocuments::capture([]),
            parameters: [],
            idempotencyKey: null,
        );
    }

    private static function requestContext(Principal $principal): RequestContext
    {
        $tenant = new TenantContext(new AccountRef(UuidV7::generate(), 'default', 'active', [], []), boxed: true);

        return new readonly class($tenant, $principal) implements RequestContext
        {
            public function __construct(private TenantContext $tenant, private Principal $principal) {}

            public function tenant(): TenantContext
            {
                return $this->tenant;
            }

            public function principal(): Principal
            {
                return $this->principal;
            }

            public function metadata(): InvocationMetadata
            {
                return new InvocationMetadata(
                    requestId: UuidV7::generate(),
                    version: 'v2',
                    operationId: 'test',
                    method: 'POST',
                    correlationId: UuidV7::generate(),
                    accept: 'application/json',
                );
            }
        };
    }
}
