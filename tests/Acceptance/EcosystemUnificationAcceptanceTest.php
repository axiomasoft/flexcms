<?php

declare(strict_types=1);

namespace Tests\Acceptance;

use FilesystemIterator;
use FlexCMS\Access\Contracts\AccessChecker;
use FlexCMS\Access\Principal as AccessPrincipal;
use FlexCMS\Bundle\SiteBundle\BundleManifestV2;
use FlexCMS\Bundle\SiteBundle\IdRemapper;
use FlexCMS\Chat\ChatModule;
use FlexCMS\Content\Editing\SaveDraft as EditingSaveDraft;
use FlexCMS\Content\Operations\SavePageSeoOperation;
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
use FlexCMS\Identity\Models\Customer;
use FlexCMS\Identity\Models\StaffUser;
use FlexCMS\Kernel\Events\EventEnvelope;
use FlexCMS\Kernel\Identifiers\UuidV7;
use FlexCMS\Kernel\Json\JcsCanonicalizer;
use FlexCMS\Kernel\Json\JcsDigest;
use FlexCMS\Kernel\Scope\ScopeMode;
use FlexCMS\Operations\Bus\BusInTransactionGuard;
use FlexCMS\Operations\Bus\BusTransport;
use FlexCMS\Operations\Bus\CompiledTopologyRouteResolver;
use FlexCMS\Operations\Definition\Data\Operation;
use FlexCMS\Operations\Definition\Enums\OperationMode;
use FlexCMS\Operations\Errors\Enums\OperationsErrorCode;
use FlexCMS\Operations\Errors\Exceptions\ApiError;
use FlexCMS\Operations\Exceptions\BusInTransactionException;
use FlexCMS\Operations\Exceptions\TopologyRouteUnavailableException;
use FlexCMS\Operations\Idempotency\Enums\IdempotencyRequirement;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use FlexCMS\Operations\Invocation\Data\OperationResult;
use FlexCMS\Operations\OperationBus;
use FlexCMS\Outbox\Classic\ClassicOutboxDispatcher;
use FlexCMS\Outbox\Classic\ClassicOutboxDriver;
use FlexCMS\Outbox\Classic\ClassicOutboxEvent;
use FlexCMS\Outbox\Classic\ClassicOutboxSchema;
use FlexCMS\Outbox\Consumer\WorkerLeaseManager;
use FlexCMS\Outbox\Schema\OutboxRoleMap;
use FlexCMS\Outbox\Schema\OutboxSchemaConfig;
use FlexCMS\Outbox\Schema\SchemaDdlBuilder;
use FlexCMS\Outbox\Writer\OutboxWriter;
use FlexCMS\Outbox\Writer\PartitionedPgOutboxDriver;
use FlexCMS\Panels\Data\SlotContext;
use FlexCMS\Panels\Exceptions\SlotVersionConflictException;
use FlexCMS\Panels\Registries\NavigationRegistry;
use FlexCMS\Panels\Registries\SlotRegistry;
use FlexCMS\Panels\Registry\PanelContributionRegistry;
use FlexCMS\Release\BuildSetup;
use FlexCMS\Release\SetupSources;
use FlexCMS\Runtime\Bootstrap\AppBootstrap;
use FlexCMS\Runtime\Enums\RuntimeTopology;
use FlexCMS\Runtime\Http\ProblemExceptionHandler;
use FlexCMS\Runtime\Topology\TopologyCompiler;
use FlexCMS\Sdk\Attributes\AllowInTransaction;
use FlexCMS\Seo\Admin\SeoMetaTabSlot;
use FlexCMS\Seo\Admin\SeoOverviewPage;
use FlexCMS\Seo\Admin\SeoPanelContribution;
use FlexCMS\Seo\Operations\UpdateSeoMetaOperation;
use FlexCMS\Seo\Repositories\SeoMetaRepository;
use FlexCMS\Site\Exceptions\MisdirectedHostException;
use FlexCMS\Site\Http\ResolveSite;
use FlexCMS\Trust\Verify\Data\TrustKey;
use FlexCMS\Trust\Verify\Data\TrustRoots;
use FlexCMS\Wire\Client\WireDeadlineBudget;
use FlexCMS\Wire\Server\WireCall;
use FlexCMS\Wire\Server\WireCommandStore;
use FlexCMS\Wire\Server\WireReplayRace;
use FlexCMS\Wire\Signing\KeyRingInterface;
use FlexCMS\Wire\Signing\WireContext;
use FlexCMS\Wire\Signing\WireHeaderConfig;
use FlexCMS\Wire\Signing\WireKey;
use FlexCMS\Wire\WireError;
use FlexCMS\Wire\WireOperation;
use FlexCMS\Wire\WireProtocol;
use FlexCMS\Wire\WireRequest;
use FlexCMS\Wire\WireResult;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Database\QueryException;
use Illuminate\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use SplFileInfo;
use stdClass;
use Symfony\Component\Process\Process;
use Tenant\Enums\IsolationMode;
use Tests\Support\TestEnvironment;

require_once dirname(__DIR__, 2).'/tools/release/BuildSetup.php';

#[AllowInTransaction(reason: 'Acceptance test fixture for local-only transaction dispatch')]
final class AcceptanceAllowInTxHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        return ['ok' => true];
    }
}

final class AcceptanceStandardHandler implements OperationHandler
{
    public function handle(RequestContext $context, array $input, array $parameters = []): array
    {
        return ['ok' => true];
    }
}

/**
 * Final ecosystem unification acceptance suite covering journeys J01-J08.
 * Cross-repo journeys J09-J10 are verified read-only against FlexCRM manifests.
 */
final class EcosystemUnificationAcceptanceTest extends TestCase
{
    private string $tmpDir = '';

    /** @var list<string> */
    private array $schemas = [];

    /** @var list<string> */
    private array $roles = [];

    /** @var list<Connection> */
    private array $connections = [];

    private ?Capsule $capsule = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir().'/flexcms_p14_acc_'.bin2hex(random_bytes(5));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->connections as $conn) {
            try {
                $conn->statement('RESET search_path');
                foreach ($this->schemas as $schema) {
                    $conn->statement("DROP SCHEMA IF EXISTS \"{$schema}\" CASCADE");
                }
                foreach ($this->roles as $role) {
                    $conn->statement("DROP ROLE IF EXISTS \"{$role}\"");
                }
                $conn->disconnect();
            } catch (\Throwable) {
                // Best-effort cleanup.
            }
        }
        $this->connections = [];
        $this->schemas = [];
        $this->roles = [];
        $this->capsule = null;
        $this->cleanupDir($this->tmpDir);
        Facade::setFacadeApplication(null);
        Facade::clearResolvedInstances();
        Container::setInstance(null);
        parent::tearDown();
    }

    public function test_j01_classic_shared_hosting_cms_topology_and_editions(): void
    {
        $root = dirname(__DIR__, 2);

        $classic = AppBootstrap::policyFor(RuntimeTopology::Classic);
        self::assertSame(500, $classic['pmMaxRequests']);
        self::assertFalse($classic['strictBackendAffinity']);
        self::assertSame('database', $classic['schedulerLockStore']);
        self::assertSame('api_wire_only', $classic['problemRoutes']);

        self::assertFalse(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/admin/pages'), RuntimeTopology::Classic));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/api/v2/pages'), RuntimeTopology::Classic));
        self::assertTrue(ProblemExceptionHandler::shouldRenderAsProblem(Request::create('/internal/v1/orders'), RuntimeTopology::Classic));

        $locks = self::readJson($root.'/config/platform/locks.json');
        foreach (['platform-core', 'cms', 'agency'] as $edition) {
            $dir = $root.'/editions/'.$edition;
            self::assertFileExists($dir.'/composer.json');
            self::assertFileExists($dir.'/composer.lock');
            self::assertFileExists($dir.'/edition.json');
            self::assertSame($locks[$edition] ?? null, hash_file('sha256', $dir.'/composer.lock'), "Lock digest mismatch for {$edition}");

            $lock = self::readJson($dir.'/composer.lock');
            $packages = is_array($lock['packages'] ?? null) ? $lock['packages'] : [];
            self::assertNotEmpty($packages);
            foreach ($packages as $pkg) {
                if (! is_array($pkg) || ! is_string($pkg['name'] ?? null)) {
                    continue;
                }
                $name = $pkg['name'];
                self::assertStringStartsNotWith('axiomasoft/commerz', $name);
                self::assertStringStartsNotWith('flexstore/', $name);
                self::assertStringStartsNotWith('examples/', $name);
                self::assertNotSame('phpunit/phpunit', $name);
            }
        }

        $kp = sodium_crypto_sign_keypair();
        $pubB64 = base64_encode(sodium_crypto_sign_publickey($kp));
        $roots = new TrustRoots(1, 'issuer-p14', $pubB64, str_repeat('a', 64), [
            new TrustKey('issuer-p14', 'flexcms', 'entitlement.v1', $pubB64, 'entitlement'),
        ]);
        $setupPath = $this->tmpDir.'/flex-setup.php';
        (new BuildSetup)->build(SetupSources::discover($root), $roots, $setupPath);

        $proc = new Process([PHP_BINARY, $setupPath, 'self-check'], $this->tmpDir);
        $proc->mustRun();
        /** @var array{ok: bool, autoloadLoaded: bool} $check */
        $check = json_decode($proc->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        self::assertTrue($check['ok']);
        self::assertFalse($check['autoloadLoaded']);
    }

    public function test_j02_app_site_scope_isolation_and_identity_tenancy_order(): void
    {
        $root = dirname(__DIR__, 2);
        $conn = $this->bootAppConnection('p14_j02');

        $this->runMigrationFile($conn, $root.'/core/runtime/database/migrations/2026_12_30_000100_create_rt_apps_tables.php');
        foreach ([
            $root.'/core/foundation/database/migrations/tenant',
            $root.'/core/identity/database/migrations',
            $root.'/core/tenancy/database/migrations/tenant',
        ] as $dir) {
            $files = glob($dir.'/*.php');
            self::assertIsArray($files);
            sort($files, SORT_STRING);
            foreach ($files as $file) {
                $this->runMigrationFile($conn, $file);
            }
        }
        $this->runMigrationFile($conn, $root.'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php');

        foreach (['users', 'customers', 'sessions', 'tnt_user_profiles', 'rt_apps', 'site_sites'] as $table) {
            self::assertTrue($conn->getSchemaBuilder()->hasTable($table), "Expected table {$table} to exist.");
        }
        self::assertSame('__Host-customer_sid', Customer::SESSION_COOKIE);
        self::assertSame('__Host-staff_sid', StaffUser::SESSION_COOKIE);

        $installId = '01950000-0000-7000-8000-000000000001';
        $siteId = '01950000-0000-7000-8000-000000000100';
        $otherAppId = '01950000-0000-7000-8000-000000000099';
        $now = '2026-12-31T00:00:00+00:00';

        $conn->table('site_sites')->insert([
            'installation_id' => $installId,
            'site_id' => $siteId,
            'account_id' => 'acc-p14',
            'handle' => 'main',
            'title' => 'Main Site',
            'default_locale' => 'ru',
            'enabled_locales' => json_encode(['ru'], JSON_THROW_ON_ERROR),
            'is_active' => true,
            'version' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $conn->table('site_bindings')->insert([
            'installation_id' => $installId,
            'binding_id' => '01950000-0000-7000-8000-000000000200',
            'site_id' => $siteId,
            'host' => 'site.p14.test',
            'path_prefix' => '/',
            'locale' => 'ru',
            'is_canonical' => true,
            'is_active' => true,
            'created_at' => $now,
        ]);

        $this->runMigrationFile($conn, $root.'/packages/site/database/migrations/2026_12_30_000200_add_app_id_to_site_sites.php');

        $expectedAppId = ExecutionContext::defaultAppIdForInstallation($installId);
        $ctx = new ExecutionContext(
            installationId: $installId,
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', $siteId),
            locale: 'ru',
            channel: 'web',
            restoreEpoch: str_repeat('a', 64),
            appId: $expectedAppId,
        );
        $proj = $ctx->toScalarProjection();
        self::assertSame($expectedAppId, $proj['appId']);
        self::assertTrue($ctx->equals(ExecutionContext::fromScalarProjection($proj)));

        $row = $conn->table('site_sites')->where('site_id', $siteId)->first();
        self::assertNotNull($row);
        self::assertSame($expectedAppId, $row->app_id);

        $capsule = $this->capsule ?? throw new \LogicException('Capsule not initialized.');
        $resolver = new ResolveSite($capsule->getDatabaseManager());
        $match = $resolver->resolve($installId, 'site.p14.test', '/', $expectedAppId);
        self::assertSame($siteId, $match->siteId);
        self::assertSame($expectedAppId, $match->appId);

        foreach ([
            ['evil.p14.test', $expectedAppId],
            ['site.p14.test', $otherAppId],
        ] as [$host, $appId]) {
            try {
                $resolver->resolve($installId, $host, '/', $appId);
                self::fail("Expected MisdirectedHostException for host={$host} appId={$appId}.");
            } catch (MisdirectedHostException $e) {
                self::assertSame(421, $e->getCode());
            }
        }
    }

    public function test_j03_seo_module_admin_kit_and_form_slot_handler(): void
    {
        $root = dirname(__DIR__, 2);
        $conn = $this->bootAppConnection('p14_j03');

        $this->runMigrationFile($conn, $root.'/packages/site/database/migrations/2026_12_16_000030_create_site_tables.php');
        $this->runMigrationFile($conn, $root.'/packages/content/database/migrations/tenant/2026_12_30_000100_create_cms_content_tables.php');
        $this->runMigrationFile($conn, $root.'/packages/publication/database/migrations/tenant/2026_12_30_000200_create_pub_release_tables.php');
        $this->runMigrationFile($conn, $root.'/packages/seo/database/migrations/2026_12_31_000100_create_seo_meta_revisions.php');

        $slots = new SlotRegistry;
        $nav = NavigationRegistry::withCoreGroups();
        $panelRegistry = (new PanelContributionRegistry(navigation: $nav, slots: $slots))
            ->register(SeoPanelContribution::contribution());

        $groupIds = array_map(static fn ($g): string => $g->id, $nav->groups('admin'));
        self::assertSame('content', $groupIds[0]);
        self::assertSame('seo', $groupIds[1]);
        self::assertFalse(SeoOverviewPage::shouldRegisterNavigation());
        self::assertCount(1, $panelRegistry->slotsFor(SeoMetaTabSlot::HOST_REGION, 'admin'));

        $installId = '01950000-0000-7000-8000-000000000001';
        $siteId = '01950000-0000-7000-8000-000000000100';
        $ctx = new ExecutionContext(
            installationId: $installId,
            tenantId: '01950000-0000-7000-8000-000000000010',
            isolationMode: IsolationMode::Single,
            scope: new ScopeDimension('01950000-0000-7000-8000-000000000010', 'site', $siteId),
            locale: 'ru',
            channel: 'admin',
            restoreEpoch: str_repeat('a', 64),
            appId: ExecutionContext::defaultAppIdForInstallation($installId),
        );

        // PG CHECK constraint forbids content.document rows inside seo_meta_revisions.
        try {
            $conn->statement(
                'INSERT INTO seo_meta_revisions (installation_id, site_id, entity_type, entity_id, locale, revision, meta_title, version)
                 VALUES (?, ?, ?, ?, ?, NULL, ?, 1)',
                [$installId, $siteId, 'content.document', '01950000-0000-7000-8000-000000009999', 'ru', 'Illegal'],
            );
            self::fail('Expected CHECK constraint to reject content.document in seo_meta_revisions.');
        } catch (QueryException) {
            self::addToAssertionCount(1);
        }

        $principal = AccessPrincipal::staff(UuidV7::generate(), $siteId);
        $app = Container::getInstance();
        $app->instance(Principal::class, $principal);

        $seoRepo = new SeoMetaRepository($conn);
        $savePageSeo = new SavePageSeoOperation($conn, new EditingSaveDraft($conn));
        $allowAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return true;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return true;
            }
        };
        $slotHandler = new SeoMetaTabSlot($seoRepo, new UpdateSeoMetaOperation($seoRepo, $savePageSeo, $allowAll), $savePageSeo);

        $productId = '01950000-0000-7000-8000-000000009001';
        $connName = $conn->getName();
        $nonCmsCtx = new SlotContext(
            slotId: SeoMetaTabSlot::SLOT_ID,
            entityType: 'store.product',
            entityId: $productId,
            executionContext: $ctx,
            hostConnection: $connName,
            locale: 'ru',
        );

        $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Widget P14'], 0);
        $saved = $seoRepo->findDraft($ctx, 'store.product', $productId, 'ru');
        self::assertNotNull($saved);
        self::assertSame(1, $saved->version);
        self::assertSame('Widget P14', $saved->metaTitle);

        try {
            $slotHandler->persist($nonCmsCtx, ['metaTitle' => 'Stale Write'], 0);
            self::fail('Expected SlotVersionConflictException (409).');
        } catch (SlotVersionConflictException $e) {
            self::assertSame(409, $e->getCode());
            self::assertSame('slot:seo', $e->source);
        }

        $denyAll = new class implements AccessChecker
        {
            public function allowed(Principal $p, string $entityKey, string $action): bool
            {
                return false;
            }

            public function canOnRecord(Principal $p, string $action, object $record): bool
            {
                return false;
            }
        };
        $deniedOp = new UpdateSeoMetaOperation($seoRepo, $savePageSeo, $denyAll);
        try {
            $deniedOp->handle($ctx, 'store.product', $productId, 'ru', ['metaTitle' => 'Denied'], 1, $principal);
            self::fail('Expected 403 permission denial.');
        } catch (RuntimeException $e) {
            self::assertSame(403, $e->getCode());
        }
    }

    public function test_j04_operation_bus_local_vs_wire_and_transaction_guard(): void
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

        $routes = new CompiledTopologyRouteResolver([
            'cms.page.save' => 'local',
            'cms.page.read' => 'local',
            'cms.page.tx_ok' => 'local',
            'crm.leads.create' => 'wire:crm-app',
        ]);
        $exec = self::makeExecContext();

        // Guard rejects both local mutations and wire:* calls inside open TX across ALL topologies.
        foreach (['classic', 'modular-box', 'distributed'] as $topology) {
            $bus = new OperationBus(
                routes: $routes,
                localTransport: $localStub,
                wireTransport: $wireStub,
                transactionGuard: new BusInTransactionGuard(static fn (): array => [$conn], $topology),
            );

            foreach (['cms.page.save', 'crm.leads.create'] as $opId) {
                try {
                    $bus->dispatch(self::makeInvocation($opId, OperationMode::Command), $exec);
                    self::fail("Expected BusInTransactionException for {$opId} in {$topology}.");
                } catch (BusInTransactionException $e) {
                    self::assertSame(409, $e->status);
                    self::assertSame('bus_in_transaction', $e->errorCode);
                    self::assertSame($topology, $e->topology);
                }
            }

            $readRes = $bus->dispatch(self::makeInvocation('cms.page.read', OperationMode::Query), $exec);
            self::assertSame(['transport' => 'local'], JsonDocuments::array($readRes->data));

            $txOkRes = $bus->dispatch(self::makeInvocation('cms.page.tx_ok', OperationMode::Command, AcceptanceAllowInTxHandler::class), $exec);
            self::assertSame(['transport' => 'local'], JsonDocuments::array($txOkRes->data));
        }

        // Outside transaction: transparent dispatch, missing idempotency key (422), unknown route (503).
        $inTx = false;
        $bus = new OperationBus(
            routes: $routes,
            localTransport: $localStub,
            wireTransport: $wireStub,
            transactionGuard: new BusInTransactionGuard(static fn (): array => [$conn], 'distributed'),
        );
        self::assertSame(['transport' => 'local'], JsonDocuments::array($bus->dispatch(self::makeInvocation('cms.page.save', OperationMode::Command), $exec)->data));
        self::assertSame(['transport' => 'wire'], JsonDocuments::array($bus->dispatch(self::makeInvocation('crm.leads.create', OperationMode::Command), $exec)->data));

        try {
            $bus->dispatch(self::makeInvocation('cms.page.save', OperationMode::Command, idempotency: IdempotencyRequirement::Required), $exec);
            self::fail('Expected 422 missing_idempotency_key.');
        } catch (ApiError $e) {
            self::assertSame(422, $e->status);
            self::assertSame(OperationsErrorCode::MissingIdempotencyKey->value, $e->errorCode);
        }

        try {
            $bus->dispatch(self::makeInvocation('unknown.op', OperationMode::Query), $exec);
            self::fail('Expected 503 topology_route_unavailable.');
        } catch (TopologyRouteUnavailableException $e) {
            self::assertSame(503, $e->status);
        }

        $compiler = new TopologyCompiler;
        $compiled = $compiler->compile(
            topology: RuntimeTopology::Distributed,
            routes: ['cms.page.read' => 'local', 'crm.leads.*' => 'wire:crm-app'],
            appSlugs: ['site'],
            operationHandlers: ['cms.page.read' => AcceptanceAllowInTxHandler::class],
            profileRoutes: ['classic' => ['cms.page.read' => 'local']],
        );
        self::assertTrue(TopologyCompiler::isClosureFree($compiled->toPhpSource()));

        try {
            $compiler->compile(RuntimeTopology::Distributed, ['crm.leads.create' => 'wire:'.UuidV7::generate()]);
            self::fail('Expected UUID wire target rejection.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        try {
            $compiler->compile(
                topology: RuntimeTopology::Classic,
                routes: ['cms.page.read' => 'local'],
                operationHandlers: ['cms.page.read' => AcceptanceAllowInTxHandler::class],
                profileRoutes: ['distributed' => ['cms.page.read' => 'wire:cms-cell']],
            );
            self::fail('Expected #[AllowInTransaction] rejection when routed to wire:*.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    public function test_j05_dual_outbox_classic_and_partitioned_pg17(): void
    {
        // Schema 1: ClassicOutboxDriver + ClassicOutboxDispatcher
        $classicSchema = 'p14_ob_cls_'.bin2hex(random_bytes(4));
        $conn = $this->bootAppConnection($classicSchema, createSchema: true);
        $conn->setTransactionManager(new DatabaseTransactionsManager);
        (new ClassicOutboxSchema)->install($conn, $classicSchema);

        $hints = [];
        $classicDriver = new ClassicOutboxDriver(
            schema: $classicSchema,
            maxAttempts: 3,
            onWakeupHint: static function (string $eventId) use (&$hints, $conn): void {
                self::assertSame(0, $conn->transactionLevel());
                $hints[] = $eventId;
            },
        );
        $dispatcher = new ClassicOutboxDispatcher($classicDriver);

        $rolledBack = self::makeClassicEvent('stream-rb', 1, ['n' => 0]);
        try {
            $conn->transaction(static function (Connection $tx) use ($classicDriver, $rolledBack): never {
                $classicDriver->publish($tx, $rolledBack);
                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
        }
        self::assertSame([], $hints);

        $e1 = self::makeClassicEvent('stream-a', 1, ['n' => 1]);
        $e2 = self::makeClassicEvent('stream-a', 2, ['n' => 2]);
        $conn->transaction(static function (Connection $tx) use ($classicDriver, $e1, $e2): void {
            $classicDriver->publish($tx, $e1);
            $classicDriver->publish($tx, $e2);
        });
        self::assertCount(2, $hints);

        $handled = [];
        $res1 = $dispatcher->handleWakeupHint($conn, 'consumer-p14', 'w1', static function (ClassicOutboxEvent $e) use (&$handled): void {
            $handled[] = $e->eventId;
        });
        self::assertSame(1, $res1->sentCount);
        self::assertSame([$e1->eventId], $handled);
        self::assertTrue($classicDriver->hasReceipt($conn, 'consumer-p14', $e1->eventId));

        self::assertTrue($classicDriver->recordReceipt($conn, 'consumer-p14', $e2->eventId));
        $res2 = $dispatcher->dispatchBatch($conn, 'consumer-p14', 'w1', static function (ClassicOutboxEvent $e) use (&$handled): void {
            $handled[] = $e->eventId;
        });
        self::assertSame(1, $res2->deduplicatedCount);
        self::assertSame([$e1->eventId], $handled);

        // Schema 2: PartitionedPgOutboxDriver + WorkerLeaseManager
        $partSchema = 'p14_ob_pg_'.bin2hex(random_bytes(4));
        $this->schemas[] = $partSchema;
        $userRow = $conn->selectOne('SELECT session_user AS u');
        self::assertInstanceOf(stdClass::class, $userRow);
        self::assertIsString($userRow->u);
        $pgRole = $userRow->u;

        $sql = (new SchemaDdlBuilder)->buildInstallSql(
            config: new OutboxSchemaConfig(schema: $partSchema),
            roleMap: new OutboxRoleMap(
                roleToCellMap: [$pgRole => 'app'],
                publisherRoles: [$pgRole],
                workerRoles: [$pgRole],
                operatorRoles: [$pgRole],
            ),
            anchorUtc: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            daysBefore: 1,
            daysAhead: 2,
        );
        /** @var literal-string $sql */
        $conn->unprepared($sql);

        $writer = new OutboxWriter(schema: $partSchema);
        $partDriver = new PartitionedPgOutboxDriver($writer);
        $envelope = $writer->buildEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'content.published',
            producerCell: 'app',
            routingScope: 'cross_plane',
            accountId: UuidV7::generate(),
            scopeId: null,
            originScopeType: 'account',
            originScopeId: 'acct-p14',
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: 'doc-p14',
            orderingSeq: 1,
            revision: 1,
            traceparent: null,
            payload: ['doc' => 'home'],
        );
        $conn->transaction(static function (Connection $tx) use ($partDriver, $envelope): void {
            $partDriver->publish($tx, $envelope, ['search']);
        });

        $lease = (new WorkerLeaseManager($partSchema))->acquire($conn, 'consumer:search', 'w1', 30);
        self::assertNotNull($lease);
    }

    public function test_j06_wire_pg17_idempotency_rls_and_duplicate_key_rejection(): void
    {
        $suffix = bin2hex(random_bytes(4));
        $schema = 'p14_wire_'.$suffix;
        $role = 'p14_wire_rls_'.$suffix;
        $conn = $this->bootAppConnection($schema, createSchema: true);

        $conn->statement("CREATE ROLE \"{$role}\" NOLOGIN NOBYPASSRLS");
        $this->roles[] = $role;
        $conn->statement("GRANT USAGE ON SCHEMA \"{$schema}\" TO \"{$role}\"");

        $store = new WireCommandStore($schema, 'cms_wire_commands', false, 3600);
        $schemaSql = $store->schemaSql('app.account_id');
        /** @var literal-string $schemaSql */
        $conn->unprepared($schemaSql);
        $conn->statement("GRANT SELECT, INSERT, UPDATE, DELETE ON \"{$schema}\".\"cms_wire_commands\" TO \"{$role}\"");

        $tenantA = UuidV7::generate();
        $tenantB = UuidV7::generate();
        $actorA = UuidV7::generate();
        $actorB = UuidV7::generate();
        $incarnation = str_repeat('z', 128);
        $call = self::makeWireCall($tenantA, $actorA, $incarnation, 'idem-p14', '{"amount":100}');

        $conn->transaction(static function (Connection $tx) use ($store, $call, $tenantA, $role): void {
            $tx->statement("SET LOCAL ROLE \"{$role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantA], false);
            $store->tryLock($tx, $call);
            self::assertNull($store->observeReplay($tx, $call));
            $store->remember($tx, $call, WireResult::applied((object) ['order_id' => 'ord-p14'], 200, 1));
        });

        $conn->transaction(static function (Connection $tx) use ($store, $call, $tenantA, $role): void {
            $tx->statement("SET LOCAL ROLE \"{$role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantA], false);
            $replay = $store->observeReplay($tx, $call);
            self::assertNotNull($replay);
            self::assertTrue($replay->replayed);

            try {
                $store->remember($tx, $call, WireResult::applied((object) ['order_id' => 'ord-p14'], 200, 1));
                self::fail('Expected WireReplayRace.');
            } catch (WireReplayRace $race) {
                self::assertTrue($race->replay->replayed);
            }
        });

        $diffPayload = self::makeWireCall($tenantA, $actorA, $incarnation, 'idem-p14', '{"amount":999}');
        $conn->transaction(static function (Connection $tx) use ($store, $diffPayload, $tenantA, $role): void {
            $tx->statement("SET LOCAL ROLE \"{$role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantA], false);
            try {
                $store->remember($tx, $diffPayload, WireResult::applied((object) ['ok' => true], 200, 2));
                self::fail('Expected 409 idempotency_payload_mismatch.');
            } catch (WireError $e) {
                self::assertSame(409, $e->status);
                self::assertSame('idempotency_payload_mismatch', $e->errorCode);
            }
        });

        $diffActor = self::makeWireCall($tenantA, $actorB, $incarnation, 'idem-p14', '{"amount":100}');
        $conn->transaction(static function (Connection $tx) use ($store, $diffActor, $tenantA, $role): void {
            $tx->statement("SET LOCAL ROLE \"{$role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantA], false);
            try {
                $store->remember($tx, $diffActor, WireResult::applied((object) ['ok' => true], 200, 2));
                self::fail('Expected 409 idempotency_scope_mismatch.');
            } catch (WireError $e) {
                self::assertSame(409, $e->status);
                self::assertSame('idempotency_scope_mismatch', $e->errorCode);
            }
        });

        $conn->transaction(static function (Connection $tx) use ($tenantB, $role, $schema): void {
            $tx->statement("SET LOCAL ROLE \"{$role}\"");
            $tx->selectOne("SELECT pg_catalog.set_config('app.account_id', ?, true)", [$tenantB], false);
            $row = $tx->selectOne("SELECT count(*) AS cnt FROM \"{$schema}\".\"cms_wire_commands\"");
            self::assertInstanceOf(stdClass::class, $row);
            self::assertIsNumeric($row->cnt);
            self::assertSame(0, (int) $row->cnt);
        });

        // Duplicate JSON keys must fail with 400 duplicate_json_key.
        $headers = new WireHeaderConfig('X-Flex', 'app-b', ['app-a', 'app-b'], 'app-b');
        $keyRing = new readonly class implements KeyRingInterface
        {
            public function signingKey(string $issuerCell): WireKey
            {
                return new WireKey('k1', str_repeat('s', 32));
            }

            public function verificationKey(string $issuerCell, string $kid): ?WireKey
            {
                return $kid === 'k1' ? $this->signingKey($issuerCell) : null;
            }
        };
        $proto = new WireProtocol($headers, $keyRing);
        $senderProto = new WireProtocol(new WireHeaderConfig('X-Flex', 'app-a', ['app-a', 'app-b'], 'app-b'), $keyRing);
        $dupBody = '{"a":1,"a":2}';
        $req = $senderProto->request($call->operation, $call->context, UuidV7::generate(), 'idem-dup', '{}', 2000, $call->traceparent);
        $dupDigest = JcsDigest::ofCanonical($dupBody);
        $rawCtx = $req->header($headers->context()) ?? '';
        $sig = 'v1;kid=k1;sig='.hash_hmac(
            'sha256',
            implode("\n", ['v1', 'POST', '/internal/v1/orders', $rawCtx, 'idem-dup', $dupDigest->value, '2000']),
            str_repeat('s', 32),
        );
        $dupReq = new WireRequest('POST', '/internal/v1/orders', [
            $headers->context() => $rawCtx,
            $headers->signature() => $sig,
            $headers->operationId() => UuidV7::generate(),
            $headers->idempotencyKey() => 'idem-dup',
            $headers->deadline() => '2000',
            $headers->digest() => $dupDigest->value,
            'Traceparent' => $call->traceparent,
            'Content-Type' => 'application/json',
        ], $dupBody);

        try {
            $proto->verifyRequest($dupReq, $call->operation);
            self::fail('Expected 400 duplicate_json_key.');
        } catch (WireError $e) {
            self::assertSame(400, $e->status);
            self::assertSame('duplicate_json_key', $e->errorCode);
        }
    }

    public function test_j07_flexstore_extracted_and_builtin_chat_with_six_vendors(): void
    {
        $root = dirname(__DIR__, 2);
        $receipt = self::readJson($root.'/docs/extraction-receipts/flexstore.json');
        self::assertSame('pre-extraction-p09', $receipt['tag'] ?? null);
        self::assertIsString($receipt['head_sha'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $receipt['head_sha']);
        self::assertIsString($receipt['archive_sha256'] ?? null);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $receipt['archive_sha256']);
        $verified = is_array($receipt['verified_against_dist'] ?? null) ? $receipt['verified_against_dist'] : [];
        self::assertSame('verified', $verified['status'] ?? null);

        foreach (['products/store', 'products/chat', 'extra/vendors/commerz', 'editions/store', 'editions/store-enterprise'] as $removed) {
            self::assertDirectoryDoesNotExist($root.'/'.$removed, "Expected {$removed} to be removed.");
        }

        self::assertDirectoryExists($root.'/packages/chat');
        $chat = new ChatModule;
        self::assertSame('cht', $chat->tablePrefix());
        $perms = $chat->permissions();
        self::assertContains('chat.read', $perms);
        self::assertContains('chat.write', $perms);

        $vendors = glob($root.'/extra/vendors/*', GLOB_ONLYDIR);
        self::assertIsArray($vendors);
        $names = array_map('basename', $vendors);
        sort($names, SORT_STRING);
        self::assertSame(['azguard', 'chatom', 'packman', 'tenant', 'themeply', 'vaulter'], $names);
    }

    public function test_j08_bitrix_meilisearch_extracted_wp_dropped_and_bundle_v2(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['flexcms-bitrix-migrate', 'flexcms-search-meilisearch'] as $repo) {
            $receipt = self::readJson($root.'/docs/extraction-receipts/'.$repo.'.json');
            self::assertSame('pre-extraction-p09', $receipt['tag'] ?? null);
            self::assertIsString($receipt['head_sha'] ?? null);
            self::assertMatchesRegularExpression('/^[0-9a-f]{40}$/', $receipt['head_sha']);
            self::assertIsString($receipt['archive_sha256'] ?? null);
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $receipt['archive_sha256']);
            $verified = is_array($receipt['verified_against_dist'] ?? null) ? $receipt['verified_against_dist'] : [];
            self::assertSame('verified', $verified['status'] ?? null);
        }

        self::assertDirectoryDoesNotExist($root.'/packages/migrate');
        self::assertDirectoryDoesNotExist($root.'/core/search-meilisearch');
        self::assertDirectoryExists($root.'/packages/seo');
        self::assertDirectoryExists($root.'/packages/bundle');

        self::assertSame('2.0', BundleManifestV2::BUNDLE_VERSION);
        $remapper = new IdRemapper;
        $srcId = (string) Str::uuid7();
        $dstId = $remapper->map('document', $srcId);
        self::assertNotSame($srcId, $dstId);
        self::assertTrue(Str::isUuid($dstId, 7));

        $wpFiles = [];
        foreach (['core', 'packages'] as $dir) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
            foreach ($it as $item) {
                if ($item instanceof SplFileInfo && str_contains($item->getFilename(), 'WordPressWxrImporter')) {
                    $wpFiles[] = $item->getPathname();
                }
            }
        }
        self::assertSame([], $wpFiles);
    }

    private function bootAppConnection(string $schemaPrefix, bool $createSchema = true): Connection
    {
        $schema = str_contains($schemaPrefix, '_') && strlen($schemaPrefix) > 12
            ? $schemaPrefix
            : $schemaPrefix.'_'.bin2hex(random_bytes(4));
        $this->schemas[] = $schema;

        $app = new Application(dirname(__DIR__, 2));
        Container::setInstance($app);
        Facade::clearResolvedInstances();
        Facade::setFacadeApplication($app);
        $events = new Dispatcher($app);
        $app->instance('events', $events);

        $capsule = new Capsule($app);
        $capsule->addConnection(TestEnvironment::pgConnectionConfig('app'), 'app');
        $capsule->getDatabaseManager()->setDefaultConnection('app');
        $capsule->setEventDispatcher($events);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $app->instance('db', $capsule->getDatabaseManager());
        $app->instance('db.schema', $capsule->getConnection('app')->getSchemaBuilder());
        $app->instance('db.connection', $capsule->getConnection('app'));

        $conn = $capsule->getConnection('app');
        if ($createSchema) {
            $conn->statement("CREATE SCHEMA \"{$schema}\"");
            $conn->statement("SET search_path TO \"{$schema}\", public, pg_temp");
        }
        $this->connections[] = $conn;
        $this->capsule = $capsule;

        return $conn;
    }

    private function runMigrationFile(Connection $conn, string $path): void
    {
        $mig = require $path;
        self::assertIsObject($mig, "Migration did not return object: {$path}");
        self::assertTrue(method_exists($mig, 'up'), "Migration missing up(): {$path}");
        $mig->up();
        $conn->getPdo();
    }

    private static function makeExecContext(): ExecutionContext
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
    private static function makeInvocation(
        string $operationId,
        OperationMode $mode,
        string $handler = AcceptanceStandardHandler::class,
        IdempotencyRequirement $idempotency = IdempotencyRequirement::Optional,
    ): OperationInvocation {
        $op = new Operation(
            module: 'flexcms/acceptance',
            id: $operationId,
            version: 'v2',
            method: $mode === OperationMode::Query ? 'GET' : 'POST',
            path: '/acceptance',
            ability: $operationId,
            handler: $handler,
            requestSchema: new JsonDocument('{"type":"object"}'),
            responseSchema: new JsonDocument('{"type":"object"}'),
            inputRules: [],
            successStatus: 200,
            mode: $mode,
            idempotency: $idempotency,
        );

        $tenant = new TenantContext(new AccountRef(UuidV7::generate(), 'default', 'active', [], []), boxed: true);
        $principal = AccessPrincipal::staff(UuidV7::generate(), UuidV7::generate());
        $reqCtx = new readonly class($tenant, $principal) implements RequestContext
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
                    operationId: 'acceptance',
                    method: 'POST',
                    correlationId: UuidV7::generate(),
                    accept: 'application/json',
                );
            }
        };

        return new OperationInvocation(
            operation: $op,
            context: $reqCtx,
            input: JsonDocuments::capture([]),
            parameters: [],
            idempotencyKey: null,
        );
    }

    /** @param array<string, mixed> $payload */
    private static function makeClassicEvent(string $orderingKey, int $seq, array $payload): EventEnvelope
    {
        $canonical = (new JcsCanonicalizer)->canonicalize(json_encode($payload, JSON_THROW_ON_ERROR));

        return new EventEnvelope(
            eventId: UuidV7::generate(),
            eventType: 'content.updated',
            schemaVersion: 1,
            occurredAt: new \DateTimeImmutable('now', new \DateTimeZone('UTC')),
            producerCell: 'app',
            routingScope: 'intra_account',
            accountId: UuidV7::generate(),
            scopeId: null,
            originScopeType: 'account',
            originScopeId: 'acct-p14',
            actorType: 'system',
            actorId: null,
            activeRoleId: null,
            orderingKey: $orderingKey,
            orderingSeq: $seq,
            revision: $seq,
            payloadSha256: JcsDigest::ofCanonical($canonical)->value,
            traceparent: null,
            causationId: null,
            correlationId: null,
            payload: $payload,
        );
    }

    private static function makeWireCall(
        string $accountId,
        string $actorId,
        string $incarnation,
        string $idempotencyKey,
        string $canonicalJson,
    ): WireCall {
        $headers = new WireHeaderConfig('X-Flex', 'app-a', ['app-a', 'app-b'], 'app-b');
        $context = WireContext::fromClaims([
            'issuer_cell' => 'app-a',
            'audience_cell' => 'app-b',
            'account_id' => $accountId,
            'incarnation' => $incarnation,
            'scope_id' => null,
            'scope_mode' => ScopeMode::System->value,
            'actor_id' => $actorId,
            'active_role_id' => null,
            'active_role_slug' => null,
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], $headers, true);

        return new WireCall(
            operation: new WireOperation('orders.create', 'POST', '/internal/v1/orders', true, true),
            operationId: UuidV7::generate(),
            idempotencyKey: $idempotencyKey,
            context: $context,
            inputHash: JcsDigest::ofCanonical($canonicalJson),
            admittedBudgetMs: 2000,
            deadline: WireDeadlineBudget::start(2000),
            traceparent: '00-'.str_repeat('a', 32).'-'.str_repeat('b', 16).'-01',
            signatureHmacSha256: 'k1;sig=abc',
            canonicalPayload: $canonicalJson,
        );
    }

    /** @return array<mixed> */
    private static function readJson(string $path): array
    {
        $raw = file_get_contents($path);
        self::assertIsString($raw, "Unreadable JSON: {$path}");
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    private function cleanupDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $it = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($it as $item) {
            if (! $item instanceof SplFileInfo) {
                continue;
            }
            if ($item->isDir() && ! $item->isLink()) {
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }
}
