<?php

declare(strict_types=1);

namespace Tests\Feature\Modules;

use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\Contracts\AccessChecker;
use Flex\Extensions\Packman\ActivationWorker;
use Flex\Extensions\Packman\HandlerPolicy;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ExecutionContextRunner;
use Flex\Foundation\Context\ExecutionContextTenantResolver;
use Flex\Foundation\Context\Laravel\DatabaseScopeControl;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Context\UnboundContext;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Data\Data\JsonDocument;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Foundation\Contracts\ReferenceOwners;
use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Foundation\Messaging\Contracts\OutboxEventConsumer;
use Flex\Foundation\Messaging\Data\EventConsumerDescriptor;
use Flex\Foundation\Messaging\EventConsumerRegistry;
use Flex\Foundation\Modules\Compiler\CompiledRegistryStore;
use Flex\Foundation\Modules\Contracts\ModuleStateStore;
use Flex\Foundation\Modules\Data\ModuleDescriptor;
use Flex\Foundation\Modules\Middleware\EnsureModuleActive;
use Flex\Kernel\Events\EventEnvelope;
use Flex\Kernel\Json\JcsCanonicalizer;
use Flex\Kernel\Json\JcsDigest;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Errors\Enums\OperationsErrorCode;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Idempotency\Enums\IdempotencyRequirement;
use Flex\Operations\Invocation\Data\ClientInvocationContext;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\OperationBus;
use Flex\Outbox\Classic\ClassicOutboxEvent;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Setup\SetupPhysicalBindingVerifier;
use Flex\Site\Filament\SitePanelContribution;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Modules\Contracts\Lifecycle\ModuleLifecycle;
use Packman\Modules\Contracts\Registry\ModuleRegistry;
use Packman\Modules\Data\Compiler\CompiledModule;
use Packman\Modules\Enums\Lifecycle\DisableReason;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;
use Tenant\Data\Context\Purpose;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\TestEnvironment;

/**
 * End-to-end assembled-app tests for T-05:
 * - Single module discovery feeds both `flex-modules.php` and Packman `modules.php`.
 * - Composition modules stay always-active with zero rows in `mod_modules`.
 * - Disabling an extension in Packman (`mod_modules` + `mod_lifecycle_log`) immediately
 *   blocks its routes, operations, and event consumers on the next request.
 */
final class AssembledModuleStateTest extends AssembledAppTestCase
{
    private const string EPOCH = '0000000000000000000000000000000000000000000000000000000000000000';

    private string $tempDir = '';

    private string $controlSchema = '';

    private string $deploymentId = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        $root = dirname(__DIR__, 3);
        foreach (['modules:compile', 'flex:modules:compile'] as $cmd) {
            $process = new Process([PHP_BINARY, $root.'/artisan', $cmd], $root);
            $process->setTimeout(60);
            $process->run();
            self::assertTrue($process->isSuccessful(), "{$cmd} failed:\n".$process->getOutput()."\n".$process->getErrorOutput());
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        $root = dirname(__DIR__, 3);
        $this->controlSchema = 'assembled_mod_ctrl_'.bin2hex(random_bytes(4));
        $this->deploymentId = (string) Str::uuid7();
        $this->tempDir = sys_get_temp_dir().'/flex-mod-state-'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0700, true);

        DB::table('site_sites')->where('site_id', $this->siteId)->update([
            'account_id' => $this->installationId,
        ]);

        $ctrlDbConfig = TestEnvironment::pgConnectionConfig('control');
        $this->app['config']->set('database.connections.control', ['search_path' => $this->controlSchema] + $ctrlDbConfig);

        /** @var object{cluster: string, db: string} $appIdentity */
        $appIdentity = DB::connection('pgsql')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');
        /** @var object{cluster: string, db: string} $ctrlIdentity */
        $ctrlIdentity = DB::connection('control')->selectOne('SELECT system_identifier::text AS cluster, current_database() AS db FROM pg_control_system()');

        $topologyFile = $this->tempDir.'/topology.json';
        file_put_contents($topologyFile, json_encode([
            'deployment' => $this->deploymentId,
            'installation' => $this->installationId,
            'appDatabase' => $appIdentity->db,
            'appCluster' => $appIdentity->cluster,
            'appRecovery' => 'app-recovery-1',
            'controlDatabase' => $ctrlIdentity->db,
            'controlCluster' => $ctrlIdentity->cluster,
            'controlRecovery' => 'control-recovery-1',
        ], JSON_THROW_ON_ERROR));
        chmod($topologyFile, 0600);

        $this->app['config']->set('flex.scope.deployment_id', $this->deploymentId);
        $this->app['config']->set('flex.scope.control_connection', 'control');
        $this->app['config']->set('flex-operations.schema.tenant.database', $appIdentity->db);
        $this->app['config']->set('flex-operations.schema.budget.database', $ctrlIdentity->db);
        $this->app['config']->set('flexcms.installation_id', $this->installationId);
        $this->app['config']->set('flexcms.restore_epoch', self::EPOCH);
        $this->app['config']->set('flexcms.deployment.topology_path', $topologyFile);
        $this->app->instance(ConfiguredInstallation::class, new ConfiguredInstallation($this->installationId, restoreEpoch: self::EPOCH));
        $this->app->scoped(PhysicalBindingVerifier::class, SetupPhysicalBindingVerifier::class);

        DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        DB::connection('control')->statement('CREATE SCHEMA '.$this->controlSchema);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => $root.'/core/system/database/migrations/control/2026_12_15_000010_install_scp_control.php',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'control',
            '--path' => $root.'/core/operations/database/migrations/budget',
            '--realpath' => true,
            '--force' => true,
        ]), Artisan::output());

        DB::statement('SET search_path TO '.self::SCHEMA.', public');
        foreach ([
            'core/foundation/database/migrations/tenant',
            'core/dam/database/migrations/tenant',
            'core/operations/database/migrations/tenant',
            'core/notifications/database/migrations/tenant',
            'core/scheduler/database/migrations/tenant',
            'core/workflow/database/migrations/tenant',
            'extra/vendors/packman/packages/modules/database/migrations/tenant',
        ] as $path) {
            self::assertSame(0, Artisan::call('migrate', [
                '--path' => $root.'/'.$path,
                '--realpath' => true,
                '--force' => true,
            ]), Artisan::output());
        }

        $this->app->make(DatabaseScopeControl::class)->register(
            $this->installationId,
            new PhysicalBinding(
                deploymentId: $this->deploymentId,
                bindingId: (string) Str::uuid7(),
                bindingGeneration: 1,
                accountIncarnation: (string) Str::uuid7(),
                restoreEpoch: self::EPOCH,
                mode: 'open',
                controlRevision: 1,
            ),
        );

        $this->enterSite($this->siteId);
    }

    protected function tearDown(): void
    {
        if ($this->controlSchema !== '') {
            DB::connection('control')->statement('DROP SCHEMA IF EXISTS '.$this->controlSchema.' CASCADE');
        }
        if ($this->tempDir !== '') {
            (new Filesystem)->deleteDirectory($this->tempDir);
        }
        parent::tearDown();
    }

    public function test_unified_discovery_and_composition_modules_always_active_without_rows(): void
    {
        $flexCompiled = $this->app->make(CompiledRegistryStore::class)->load();
        $flexNames = array_map(static fn (ModuleDescriptor $m): string => $m->name, $flexCompiled->modules);
        $packmanNames = array_map(static fn (CompiledModule $m): string => $m->composerName, $this->app->make(ModuleRegistry::class)->all());

        sort($flexNames, SORT_STRING);
        sort($packmanNames, SORT_STRING);

        self::assertSame($flexNames, $packmanNames);

        // These modules extend existing panels. None owns a complete Packman panel.
        foreach ($this->app->make(ModuleRegistry::class)->all() as $module) {
            self::assertSame([], $module->panelProviders);
        }
        $site = array_find($flexCompiled->modules, static fn (ModuleDescriptor $descriptor): bool => $descriptor->name === 'flexcms/site');
        self::assertNotNull($site);
        self::assertSame([SitePanelContribution::class], $site->panelContributions);
        self::assertContains(HandlerPolicy::MODULE, $packmanNames);

        // Composition modules are always active with zero rows in mod_modules.
        self::assertSame(0, DB::table('mod_modules')->count());
        $store = $this->app->make(ModuleStateStore::class);
        foreach (['flexcms/site', 'flexcms/content', 'flexcms/publication', 'flexcms/forms'] as $name) {
            self::assertTrue($store->isModuleActive($name), "Expected composition module {$name} to be active.");
        }
        self::assertFalse($store->isModuleActive(HandlerPolicy::MODULE));
    }

    public function test_disabling_extension_blocks_routes_operations_and_event_consumers_on_next_request(): void
    {
        $scope = $this->app->make(ExecutionContext::class);
        $staff = $this->createStaff();
        $runner = $this->app->make(ExecutionContextRunner::class);
        $workAuth = new WorkAuthentication($this->app);

        // Grant lifecycle operator gate for enable/disable in this test.
        $this->app->make(Gate::class)->define('flex.lifecycle.disable', static fn (): bool => true);
        $this->app->instance(AccessChecker::class, new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        });

        // Register test route middleware instance, v2 operation, and event consumer for the extension.
        $middleware = $this->app->make(EnsureModuleActive::class);
        $next = static fn (Request $request): Response => new Response('ext-ok', Response::HTTP_OK);

        $handler = new class implements OperationHandler
        {
            public function handle(RequestContext $context, array $input, array $parameters): array
            {
                return ['ok' => true, 'module' => HandlerPolicy::MODULE];
            }
        };
        $this->app->instance($handler::class, $handler);

        $operation = new Operation(
            module: HandlerPolicy::MODULE,
            id: 'ext.ping',
            version: 'v2',
            method: 'POST',
            path: '/api/v2/ext/ping',
            ability: 'ext.ping',
            handler: $handler::class,
            requestSchema: new JsonDocument('{"type":"object","properties":{}}'),
            responseSchema: new JsonDocument('{"type":"object","properties":{"ok":{"type":"boolean"}}}'),
            inputRules: [],
            successStatus: 200,
            idempotency: IdempotencyRequirement::Optional,
            effectMode: 'read_only',
        );
        $innerRegistry = $this->app->make(OperationRegistry::class);
        $this->app->instance(OperationRegistry::class, new class($innerRegistry, $operation) implements OperationRegistry
        {
            public function __construct(
                private readonly OperationRegistry $inner,
                private readonly Operation $operation,
            ) {}

            public function fingerprint(): string
            {
                return hash('sha256', $this->inner->fingerprint().$this->operation->id);
            }

            public function all(string $version): array
            {
                return [...$this->inner->all($version), $this->operation];
            }

            public function match(string $version, string $method, string $path): array
            {
                if ($version === 'v2' && strtoupper($method) === 'POST' && $path === '/api/v2/ext/ping') {
                    return [$this->operation, []];
                }

                return $this->inner->match($version, $method, $path);
            }

            public function find(string $version, string $operationId): ?Operation
            {
                if ($version === 'v2' && $operationId === $this->operation->id) {
                    return $this->operation;
                }

                return $this->inner->find($version, $operationId);
            }
        });

        $consumer = new class implements OutboxEventConsumer
        {
            public int $runs = 0;

            public function consume(ExecutionContext $context, ClassicOutboxEvent $event): void
            {
                $this->runs++;
            }
        };
        $this->app->instance($consumer::class, $consumer);
        $this->app->make(EventConsumerRegistry::class)->register(
            new EventConsumerDescriptor(HandlerPolicy::MODULE, 'ext:ping_consumer', 'ext.pinged', 1, $consumer::class),
        );

        $lifecycle = $this->app->make(ModuleLifecycle::class);

        // 1. Enable extension via Packman ModuleLifecycle on real mod_modules + mod_lifecycle_log.
        $runner->run($scope, new Purpose('test:enable'), function () use ($workAuth, $staff, $lifecycle): void {
            $workAuth->run($staff, function () use ($staff, $lifecycle): void {
                $this->app->make(ActivationWorker::class)->run($staff->id, static function () use ($lifecycle): void {
                    $lifecycle->enable(HandlerPolicy::MODULE, 'standard', false);
                });
            });
        });

        self::assertSame('enabled', DB::table('mod_modules')->where('name', HandlerPolicy::MODULE)->value('state'));

        // 2. While enabled: route, operation, and outbox consumer all execute cleanly.
        self::assertSame(
            Response::HTTP_OK,
            $middleware->handle(Request::create('/ext/ping'), $next, HandlerPolicy::MODULE)->getStatusCode(),
        );

        $runner->run($scope, new Purpose('test:op-enabled'), function () use ($workAuth, $staff, $operation, $scope): void {
            $workAuth->run($staff, function () use ($staff, $operation, $scope): void {
                $tenant = $this->app->make(TenantContextResolver::class)->current();
                $reqCtx = new ClientInvocationContext(
                    tenantContext: $tenant,
                    authenticatedPrincipal: $staff,
                    requestMetadata: new InvocationMetadata(requestId: 'req-enabled-1', version: 'v2', operationId: 'ext.ping', method: 'POST'),
                    client: 'test-client',
                );
                $invocation = new OperationInvocation(
                    operation: $operation,
                    context: $reqCtx,
                    input: new JsonDocument('{}'),
                    parameters: [],
                    idempotencyKey: null,
                    clientId: 'test-client',
                );
                $res = $this->app->make(OperationBus::class)->dispatch($invocation, $scope);
                self::assertTrue(JsonDocuments::map($res->data)['ok'] ?? false);
            });
        });

        $ev1 = $this->publishExtensionEvent($scope, 'ext.pinged', 1);
        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true]));
        self::assertSame(1, $consumer->runs);
        self::assertSame('sent', DB::table('sys_outbox_events')->where('event_id', $ev1)->value('status'));

        // 3. Disable extension via Packman ModuleLifecycle at account scope (non-workspace operator grant).
        $this->app->instance(ReferenceOwners::class, new class implements ReferenceOwners
        {
            public function resolve(DataScope $scope, string $producer, string $kind, array $witness): array
            {
                return [];
            }
        });
        $account = new AccountRef($this->installationId, 'boxed', 'active', [], []);
        $holder = $this->app->make(ContextStateHolder::class);
        $previousContext = $holder->current();
        $holder->restore(UnboundContext::instance());
        try {
            $this->app->make(ExecutionContextTenantResolver::class)->runUnscopedConsole(
                $account,
                static function () use ($workAuth, $staff, $lifecycle): void {
                    $workAuth->run($staff, static function () use ($lifecycle): void {
                        $lifecycle->disable(HandlerPolicy::MODULE, DisableReason::Manual);
                    });
                },
            );
        } finally {
            $holder->restore($previousContext);
        }

        self::assertSame('disabled', DB::table('mod_modules')->where('name', HandlerPolicy::MODULE)->value('state'));

        // 4. Immediately on the next request (same container/middleware instance): all three are blocked!
        self::assertSame(
            Response::HTTP_NOT_FOUND,
            $middleware->handle(Request::create('/ext/ping'), $next, HandlerPolicy::MODULE)->getStatusCode(),
        );

        $runner->run($scope, new Purpose('test:op-disabled'), function () use ($workAuth, $staff, $operation, $scope): void {
            $workAuth->run($staff, function () use ($staff, $operation, $scope): void {
                $tenant = $this->app->make(TenantContextResolver::class)->current();
                $reqCtx = new ClientInvocationContext(
                    tenantContext: $tenant,
                    authenticatedPrincipal: $staff,
                    requestMetadata: new InvocationMetadata(requestId: 'req-disabled-1', version: 'v2', operationId: 'ext.ping', method: 'POST'),
                    client: 'test-client',
                );
                $invocation = new OperationInvocation(
                    operation: $operation,
                    context: $reqCtx,
                    input: new JsonDocument('{}'),
                    parameters: [],
                    idempotencyKey: null,
                    clientId: 'test-client',
                );
                try {
                    $this->app->make(OperationBus::class)->dispatch($invocation, $scope);
                    self::fail('Expected ApiError(404) for disabled extension operation.');
                } catch (ApiError $e) {
                    self::assertSame(404, $e->status);
                    self::assertSame(OperationsErrorCode::ModuleUnavailable, $e->errorDescriptor()->errorCode);
                }
            });
        });

        $ev2 = $this->publishExtensionEvent($scope, 'ext.pinged', 1);
        self::assertSame(Command::SUCCESS, Artisan::call('flex:events:work', ['--once' => true]));
        self::assertSame(1, $consumer->runs, 'Disabled extension event consumer must not run.');
        self::assertSame('sent', DB::table('sys_outbox_events')->where('event_id', $ev2)->value('status'));
    }

    private function publishExtensionEvent(ExecutionContext $scope, string $eventType, int $version): string
    {
        $eventId = (string) Str::uuid7();
        $payload = [
            '_context' => $scope->toScalarProjection(),
            '_eventVersion' => $version,
            'installationId' => $scope->installationId,
            'siteId' => $scope->scope->scopeId,
            'restoreEpoch' => $scope->restoreEpoch,
        ];
        $canonical = (new JcsCanonicalizer)->canonicalize(json_encode(
            $payload,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION,
        ));
        $envelope = new EventEnvelope(
            eventId: $eventId,
            eventType: $eventType,
            schemaVersion: $version,
            occurredAt: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            producerCell: 'test',
            routingScope: 'intra_account',
            accountId: $scope->tenantId,
            scopeId: $scope->scope->scopeId,
            originScopeType: 'site',
            originScopeId: $scope->scope->scopeId,
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'ext:'.$eventId,
            orderingSeq: 1,
            revision: 0,
            payloadSha256: JcsDigest::ofCanonical($canonical)->value,
            traceparent: null,
            causationId: null,
            correlationId: $eventId,
            payload: $payload,
        );

        DB::transaction(function () use ($envelope): void {
            $this->app->make(EventPublisherInterface::class)->publish(DB::connection(), $envelope);
        });

        return $eventId;
    }
}
