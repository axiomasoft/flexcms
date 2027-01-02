<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Operations;

use Closure;
use Flex\Access\Enums\PrincipalKind;
use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Kernel\Scope\TenantBindingExpectation;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Authorization\Laravel\DeclaredFieldAuthorizer;
use Flex\Operations\Bus\BoxControlPlane;
use Flex\Operations\Bus\BusInTransactionGuard;
use Flex\Operations\Bus\BusTransport;
use Flex\Operations\Bus\CompiledTopologyRouteResolver;
use Flex\Operations\Bus\LocalBusTransport;
use Flex\Operations\Bus\OperationBusInvokerAdapter;
use Flex\Operations\Bus\WireBusTransport;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Exceptions\BusInTransactionException;
use Flex\Operations\Exceptions\TopologyRouteUnavailableException;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Contracts\OperationInvoker;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\Invocation\Data\OperationResult;
use Flex\Operations\Invocation\Internal\DefaultOperationInvoker;
use Flex\Operations\Laravel\OperationBusRegistrar;
use Flex\Operations\OperationBus;
use Flex\Operations\Validation\Data\JsonObject;
use Flex\Operations\Validation\Data\SchemaHandle;
use Flex\Operations\Validation\Data\SchemaValidation;
use Flex\Sdk\Attributes\AllowInTransaction;
use Flex\Tools\Contracts\ToolExecutionGuard;
use Flex\Tools\Contracts\ToolPolicy;
use Flex\Tools\Contracts\ToolSchemaValidator;
use Flex\Tools\Data\ToolCall;
use Flex\Tools\Data\ToolDescriptor;
use Flex\Tools\Data\ToolResult;
use Flex\Tools\Internal\AiAgentPolicyGuard;
use Flex\Tools\Internal\GuardedToolInvoker;
use Flex\Tools\Internal\ToolDescriptorFactory;
use Flex\Tools\Internal\ToolOperationResolver;
use Flex\Wire\Client\WireClient;
use Flex\Wire\Signing\KeyRingInterface;
use Flex\Wire\Signing\WireContext;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\Signing\WireKey;
use Flex\Wire\Testing\ContractDouble;
use Flex\Wire\Testing\DoubleServer;
use Flex\Wire\WireOperation;
use Flex\Wire\WireProtocol;
use Illuminate\Container\Container;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Compiler\CompiledModule;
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
            transactionGuard: new BusInTransactionGuard(static fn (): array => [$conn]),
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
            self::assertSame(RuntimeTopology::Classic, $e->topology);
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

    public function test_tool_reference_must_match_the_declaring_module_and_version(): void
    {
        $operation = self::invocation('leads.submit', OperationMode::Command)->operation;
        $registry = $this->createMock(OperationRegistry::class);
        $registry->expects(self::never())->method('all');
        $registry->expects(self::once())->method('find')->with('v2', 'leads.submit')->willReturn($operation);
        $references = new ToolOperationResolver($registry);
        $api = Api::exposeTool(
            operationId: 'leads.submit',
            operationVersion: 'v2',
            code: 'leads.submit',
            toolVersion: 'v1',
            sideEffect: 'write',
            idempotency: 'domain-key',
            argumentSchema: ['type' => 'object'],
            resultSchema: ['type' => 'object'],
        );
        $api->declaringModule = 'example/other';
        self::assertNull($references->resolve(ToolDescriptorFactory::fromDeclaration($api)));
        $api->declaringModule = $operation->module;
        $api->operationRef = 'v1:leads.submit';
        self::assertNull($references->resolve(ToolDescriptorFactory::fromDeclaration($api)));
        $api->operationRef = null;
        self::assertNull($references->resolve(ToolDescriptorFactory::fromDeclaration($api)));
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
        $actorId = UuidV7::generate();
        $wireContextFactory = static fn (ExecutionContext $exec, string $targetAppSlug): WireContext => WireContext::fromClaims([
            'issuer_cell' => 'cms',
            'audience_cell' => $targetAppSlug,
            'account_id' => $exec->tenantId,
            'incarnation' => str_repeat('a', 128),
            'scope_id' => null,
            'scope_mode' => ScopeMode::System->value,
            'actor_id' => $actorId,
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
        $adapter = new OperationBusInvokerAdapter(
            bus: $bus,
            contextResolver: static function (OperationInvocation $invocation): ExecutionContext {
                $tenantId = $invocation->context->tenant()->id();

                return new ExecutionContext(
                    installationId: $tenantId,
                    tenantId: $tenantId,
                    isolationMode: IsolationMode::Single,
                    scope: new ScopeDimension($tenantId, 'tenant', $tenantId),
                    locale: 'en',
                    channel: 'operation',
                    restoreEpoch: str_repeat('0', 64),
                    appId: ExecutionContext::defaultAppIdForInstallation($tenantId),
                );
            },
        );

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

        $opRegistry = $this->createMock(OperationRegistry::class);
        $opRegistry->expects(self::never())->method('all');
        $opRegistry->expects(self::once())->method('find')->with('v2', 'leads.submit')->willReturn($op);

        $invoker = new GuardedToolInvoker($modules, $policy, $schemas, $guard, new Container, $adapter, new ToolOperationResolver($opRegistry));
        $result = $invoker->invoke(
            self::requestContext(AccessPrincipal::staff($actorId, UuidV7::generate())),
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

    public function test_modular_box_pins_isolation_then_switches_role_before_invocation(): void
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

        $exec = self::execContext();
        $invocation = self::invocation('cms.page.save', OperationMode::Command, tenantId: $exec->tenantId);
        $scope = new ScopeContext(
            gucPrefix: 'app',
            accountId: $exec->tenantId,
            incarnation: str_repeat('a', 128),
            scopeId: $exec->scope->scopeId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$exec->scope->scopeId],
            actorId: $invocation->context->principal()->principalId(),
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(['public']),
            binding: new TenantBindingExpectation('test', str_repeat('a', 128)),
            statementTimeoutMs: 1000,
        );
        $modules = self::createStub(ModuleRegistry::class);
        $modules->method('get')->willReturn(new CompiledModule($invocation->operation->module, null, 'cms_content', [], [], []));

        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver(['cms.page.save' => 'local']),
            localTransport: new LocalBusTransport(
                invoker: $inner,
                box: new BoxControlPlane($modules, static fn (): ConnectionInterface => $conn, static fn (): ScopeContext => $scope),
            ),
        );

        $res = $bus->dispatch($invocation, $exec);

        self::assertSame(['ok' => true], JsonDocuments::array($res->data));
        self::assertSame([
            ['txLevel' => 1, 'sql' => 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED'],
            ['txLevel' => 1, 'sql' => 'SET LOCAL ROLE "cms_content_runtime"'],
            ['txLevel' => 1, 'sql' => 'HANDLER_EXECUTE'],
        ], $statements);
    }

    public function test_dispatch_supplies_the_declared_budget_without_renewing_a_callers_deadline(): void
    {
        $transport = self::createStub(BusTransport::class);
        $transport->method('dispatch')->willReturnCallback(static fn (OperationInvocation $invocation): OperationResult => new OperationResult(
            JsonDocuments::capture(['deadline' => $invocation->deadlineMonotonicNs]),
        ));
        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver(['archive.read' => 'wire:archive']),
            localTransport: $transport,
            wireTransport: $transport,
            monotonicClockNs: static fn (): int => 10_000_000_000,
        );

        $initial = self::invocation('archive.read', OperationMode::Query, defaultTimeoutMs: 750);
        $nested = self::invocation('archive.read', OperationMode::Query, deadlineMonotonicNs: 10_300_000_000, defaultTimeoutMs: 750);
        self::assertSame(['deadline' => 10_750_000_000], JsonDocuments::array($bus->dispatch($initial, self::execContext())->data));
        self::assertSame(['deadline' => 10_300_000_000], JsonDocuments::array($bus->dispatch($nested, self::execContext())->data));
    }

    public function test_deadline_admission_enforced_for_local_and_wire_routes(): void
    {
        $nowNs = 10_000_000_000;
        $local = self::createStub(BusTransport::class);
        $local->method('dispatch')->willReturn(new OperationResult(JsonDocuments::capture(['transport' => 'local'])));
        $wire = self::createStub(BusTransport::class);
        $wire->method('dispatch')->willReturn(new OperationResult(JsonDocuments::capture(['transport' => 'wire'])));

        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver([
                'content.read' => 'local',
                'leads.submit' => 'wire:lead-svc',
            ]),
            localTransport: $local,
            wireTransport: $wire,
            monotonicClockNs: static function () use (&$nowNs): int {
                /** @var int $nowNs */
                return $nowNs;
            },
        );

        // Expired local deadline -> 504 DeadlineExceeded
        try {
            $bus->dispatch(
                self::invocation('content.read', OperationMode::Query, deadlineMonotonicNs: $nowNs),
                self::execContext(),
            );
            self::fail('Expected ApiError(DeadlineExceeded) for expired local deadline.');
        } catch (ApiError $e) {
            self::assertSame(OperationsErrorCode::DeadlineExceeded->value, $e->errorCode);
            self::assertSame(504, $e->status);
        }

        // Wire route with remaining budget < 151ms -> 504 DeadlineExceeded
        try {
            $bus->dispatch(
                self::invocation('leads.submit', OperationMode::Command, deadlineMonotonicNs: $nowNs + 100_000_000),
                self::execContext(),
            );
            self::fail('Expected ApiError(DeadlineExceeded) for insufficient wire receiver budget.');
        } catch (ApiError $e) {
            self::assertSame(OperationsErrorCode::DeadlineExceeded->value, $e->errorCode);
            self::assertSame(504, $e->status);
        }

        // Valid budget succeeds on both local and wire routes
        $localRes = $bus->dispatch(
            self::invocation('content.read', OperationMode::Query, deadlineMonotonicNs: $nowNs + 500_000_000),
            self::execContext(),
        );
        self::assertSame(['transport' => 'local'], JsonDocuments::array($localRes->data));

        $wireRes = $bus->dispatch(
            self::invocation('leads.submit', OperationMode::Command, deadlineMonotonicNs: $nowNs + 500_000_000),
            self::execContext(),
        );
        self::assertSame(['transport' => 'wire'], JsonDocuments::array($wireRes->data));
    }

    public function test_field_projection_enforced_through_operation_bus(): void
    {
        $handler = new class implements OperationHandler
        {
            public bool $called = false;

            public function handle(RequestContext $context, array $input, array $parameters = []): array
            {
                $this->called = true;

                return ['title' => 'Public', 'secret' => 'hidden'];
            }
        };

        $container = new Container;
        $container->instance($handler::class, $handler);

        $modules = self::createStub(ModuleRegistry::class);
        $modules->method('isActive')->willReturn(true);
        $clientScopes = self::createStub(ClientScopeAuthorizer::class);
        $clientScopes->method('allows')->willReturn(true);
        $authorizer = self::createStub(OperationAuthorizer::class);
        $authorizer->method('allows')->willReturn(true);

        $invoker = new DefaultOperationInvoker(
            modules: $modules,
            clientScopes: $clientScopes,
            authorizer: $authorizer,
            fields: new DeclaredFieldAuthorizer,
            container: $container,
        );

        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver(['cms.page.update' => 'local']),
            localTransport: new LocalBusTransport($invoker),
        );

        $op = new Operation(
            module: 'flexcms/content',
            id: 'cms.page.update',
            version: 'v2',
            method: 'POST',
            path: '/pages/update',
            ability: 'cms.document.write',
            handler: $handler::class,
            requestSchema: new JsonDocument('{"type":"object"}'),
            responseSchema: new JsonDocument('{"type":"object"}'),
            inputRules: [],
            successStatus: 200,
            mode: OperationMode::Command,
            idempotency: IdempotencyRequirement::Optional,
            readFields: ['title'],
            writeFields: ['title'],
        );

        // Forbidden write field rejected before handler executes
        try {
            $bus->dispatch(
                new OperationInvocation(
                    operation: $op,
                    context: self::requestContext(AccessPrincipal::staff(UuidV7::generate(), UuidV7::generate())),
                    input: JsonDocuments::capture(['title' => 'Ok', 'secret' => 'nope']),
                    parameters: [],
                    idempotencyKey: null,
                ),
                self::execContext(),
            );
            self::fail('Expected ApiError for forbidden write field.');
        } catch (ApiError $e) {
            self::assertSame(403, $e->status);
            self::assertSame(OperationsErrorCode::AccessDenied->value, $e->errorCode);
            self::assertFalse($handler->called);
        }

        // Allowed write field succeeds and undeclared read field is pruned from output
        $res = $bus->dispatch(
            new OperationInvocation(
                operation: $op,
                context: self::requestContext(AccessPrincipal::staff(UuidV7::generate(), UuidV7::generate())),
                input: JsonDocuments::capture(['title' => 'Allowed']),
                parameters: [],
                idempotencyKey: null,
            ),
            self::execContext(),
        );
        self::assertTrue($handler->called);
        self::assertSame(['title' => 'Public'], JsonDocuments::array($res->data));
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

    public function test_ai_forbidden_actions_single_owner_blocks_before_idempotency_and_removes_bypass_hooks(): void
    {
        self::assertSame(OperationBus::AI_FORBIDDEN_ACTIONS, AiAgentPolicyGuard::FORBIDDEN_CATEGORIES);

        $busCtor = new \ReflectionMethod(OperationBus::class, '__construct');
        $busParams = array_map(static fn (\ReflectionParameter $p): string => $p->getName(), $busCtor->getParameters());
        self::assertNotContains('aiPolicyCheck', $busParams);

        $adapterCtor = new \ReflectionMethod(OperationBusInvokerAdapter::class, '__construct');
        $contextParam = array_find($adapterCtor->getParameters(), static fn (\ReflectionParameter $param): bool => $param->getName() === 'contextResolver');
        self::assertNotNull($contextParam);
        self::assertFalse($contextParam->isOptional());

        $transport = $this->createMock(BusTransport::class);
        $transport->expects(self::exactly(count(OperationBus::AI_FORBIDDEN_ACTIONS)))
            ->method('dispatch')
            ->willReturn(new OperationResult(JsonDocuments::capture(['ok' => true])));

        $routes = [];
        foreach (OperationBus::AI_FORBIDDEN_ACTIONS as $action) {
            $routes["test.{$action}"] = 'local';
        }
        $bus = new OperationBus(
            routes: new CompiledTopologyRouteResolver($routes),
            localTransport: $transport,
        );

        $aiPrincipal = AccessPrincipal::aiAgent(
            id: UuidV7::generate(),
            agentClientId: 'bot-1',
            delegatingUserId: UuidV7::generate(),
            tenantId: UuidV7::generate(),
        );
        $staffPrincipal = AccessPrincipal::staff(UuidV7::generate(), UuidV7::generate());

        foreach (OperationBus::AI_FORBIDDEN_ACTIONS as $action) {
            $op = new Operation(
                module: 'flexcms/test',
                id: "test.{$action}",
                version: 'v2',
                method: 'POST',
                path: "/{$action}",
                ability: "test.{$action}",
                handler: TestStandardHandler::class,
                requestSchema: new JsonDocument('{"type":"object"}'),
                responseSchema: new JsonDocument('{"type":"object"}'),
                inputRules: [],
                successStatus: 200,
                mode: OperationMode::Command,
                idempotency: IdempotencyRequirement::Required,
            );

            try {
                $bus->dispatch(
                    new OperationInvocation(
                        operation: $op,
                        context: self::requestContext($aiPrincipal),
                        input: JsonDocuments::capture([]),
                        parameters: [],
                        idempotencyKey: null,
                    ),
                    self::execContext(),
                );
                self::fail("Expected 403 Forbidden for AI action {$action}.");
            } catch (ApiError $error) {
                self::assertSame(403, $error->status, "AI action {$action} must fail with 403 before idempotency check.");
            }

            // Staff principal with a required idempotency key is not blocked by AI stop-list.
            $res = $bus->dispatch(
                new OperationInvocation(
                    operation: $op,
                    context: self::requestContext($staffPrincipal),
                    input: JsonDocuments::capture([]),
                    parameters: [],
                    idempotencyKey: "staff-key-{$action}",
                ),
                self::execContext(),
            );
            self::assertSame(['ok' => true], JsonDocuments::array($res->data));
        }
    }

    public function test_operation_bus_resolves_from_container_before_operation_invoker(): void
    {
        $inner = self::createStub(OperationInvoker::class);
        $inner->method('invoke')->willReturn(new OperationResult(JsonDocuments::capture(['source' => 'stub'])));

        // Order 1: resolve OperationBus BEFORE OperationInvoker.
        $app1 = new Application(dirname(__DIR__, 4));
        $app1->instance(RuntimeTopology::class, RuntimeTopology::Classic);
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
        $app2->instance(RuntimeTopology::class, RuntimeTopology::Classic);
        $app2->bind(OperationInvoker::class, static fn (): OperationInvoker => $inner);
        (new OperationBusRegistrar)->register($app2);

        $invoker2 = $app2->make(OperationInvoker::class);
        self::assertInstanceOf(OperationBusInvokerAdapter::class, $invoker2);
        $bus2 = $app2->make(OperationBus::class);
        self::assertSame($invoker2->bus(), $bus2);
        $invokeRes2 = $invoker2->invoke(self::invocation('content.read', OperationMode::Query));
        self::assertSame(['source' => 'stub'], JsonDocuments::array($invokeRes2->data));
    }

    public function test_operation_bus_is_scoped_and_refreshes_after_forget_scoped_instances(): void
    {
        $resolvedCount = 0;
        $app = new Application(dirname(__DIR__, 4));
        $app->instance(RuntimeTopology::class, RuntimeTopology::Classic);
        $app->scoped(OperationInvoker::class, static function () use (&$resolvedCount): OperationInvoker {
            $resolvedCount++;
            $stub = self::createStub(OperationInvoker::class);
            $stub->method('invoke')->willReturn(new OperationResult(JsonDocuments::capture(['gen' => $resolvedCount])));

            return $stub;
        });
        (new OperationBusRegistrar)->register($app);

        $bus1 = $app->make(OperationBus::class);
        $res1 = $bus1->dispatch(self::invocation('content.read', OperationMode::Query), self::execContext());
        self::assertSame(['gen' => 1], JsonDocuments::array($res1->data));

        $app->forgetScopedInstances();

        $bus2 = $app->make(OperationBus::class);
        self::assertNotSame($bus1, $bus2);
        $res2 = $bus2->dispatch(self::invocation('content.read', OperationMode::Query), self::execContext());
        self::assertSame(['gen' => 2], JsonDocuments::array($res2->data));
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
        ?int $deadlineMonotonicNs = null,
        ?string $tenantId = null,
        ?int $defaultTimeoutMs = null,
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
            defaultTimeoutMs: $defaultTimeoutMs,
        );

        return new OperationInvocation(
            operation: $op,
            context: self::requestContext($principal ?? AccessPrincipal::staff(UuidV7::generate(), $tenantId ?? UuidV7::generate()), $tenantId),
            input: JsonDocuments::capture([]),
            parameters: [],
            idempotencyKey: null,
            deadlineMonotonicNs: $deadlineMonotonicNs,
        );
    }

    private static function requestContext(Principal $principal, ?string $tenantId = null): RequestContext
    {
        $tenant = new TenantContext(new AccountRef($tenantId ?? UuidV7::generate(), 'default', 'active', [], []), boxed: true);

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
