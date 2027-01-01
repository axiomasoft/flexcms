<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use App\Composition\Capability;
use App\Composition\Compositions;
use App\Composition\Edition;
use App\Composition\Tenancy\AccountAuthorizationServiceProvider;
use AzGuard\Exceptions\Changes\TenantMismatchException;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use DateTimeImmutable;
use DateTimeZone;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Data\RecordContext;
use Flex\Access\Principal;
use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\PhysicalBindingVerifier;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\ScopeStale;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Kernel\Database\TenantContextSwitchException;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Operations\Bus\CompiledTopologyRouteResolver;
use Flex\Operations\Bus\OperationRouteResolver;
use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Errors\Exceptions\ApiError;
use Flex\Operations\Invocation\Data\ClientInvocationContext;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\OperationBus;
use Flex\Outbox\Contracts\EventPublisherInterface;
use Flex\Outbox\Schema\OutboxRoleMap;
use Flex\Outbox\Schema\OutboxSchemaConfig;
use Flex\Outbox\Schema\SchemaDdlBuilder;
use Flex\Outbox\Writer\OutboxWriter;
use Flex\Outbox\Writer\PartitionedPgOutboxDriver;
use Flex\Runtime\Bootstrap\CellRuntimeBindings;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\Tenancy\CellTenantBinding;
use Flex\Runtime\Tenancy\CellTenantRuntimeFactory;
use Flex\Runtime\Wire\MountedWireKeys;
use Flex\Tenancy\Account\Contracts\AccountRead;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Flex\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Flex\Tenancy\Runtime\Contracts\TenantBindingAuthority;
use Flex\Wire\Client\WireTransportInterface;
use Flex\Wire\Server\PgAccessEpochFence;
use Flex\Wire\Signing\WireHeaderConfig;
use Flex\Wire\WireProtocol;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\IsolationMode;
use Tenant\Exceptions\Context\ContextDenied;
use Tests\Support\Topology\AccountDatabase;
use Tests\Support\Topology\CellAccount;
use Tests\Support\Topology\TopologyTestCase;
use Tests\Support\Topology\WireReceiver;

final class AssembledDistributedTest extends TopologyTestCase
{
    protected function additionalProviders(): array
    {
        $enabled = Compositions::providersFor(Edition::Cms, Capability::Tenancy);
        self::assertContains(AccountAuthorizationServiceProvider::class, $enabled);
        self::assertNotContains(AccountAuthorizationServiceProvider::class, Compositions::providersFor(Edition::Cms));
        self::assertNotContains(AccountAuthorizationServiceProvider::class, Compositions::providersFor(Edition::PlatformCore, Capability::Tenancy));

        return array_values(array_diff($enabled, Compositions::providersFor(Edition::Cms)));
    }

    protected function prepareAssembledApplication(Application $app): void
    {
        $receiver = $this->accountDatabase('receiver');
        $binding = new CellTenantBinding(
            $receiver->accountId,
            $receiver->binding->incarnation,
            $receiver->binding->resourceRef,
            (string) $receiver->binding->recoveryGeneration,
        );
        $app->instance(TenantRuntime::class, CellTenantRuntimeFactory::buildRuntime(static fn (): CellTenantBinding => $binding));
        $physical = new PhysicalBinding(UuidV7::generate(), $binding->resourceRef, 1, $binding->incarnation, bin2hex(random_bytes(32)));
        $authority = new CellAccount($binding, $physical);
        $app->instance(PhysicalBinding::class, $physical);
        $app->instance(AccountIsolationMapper::class, $authority);
        $app->instance(TenantBindingAuthority::class, $authority);
    }

    protected function configureAssembledApplication(Repository $config): void
    {
        $config->set([
            'runtime.topology' => RuntimeTopology::Distributed->value,
            'topology.routes' => ['cms.page.create_draft' => 'wire:receiver'],
            'runtime.cells' => ['central', 'issuer', 'receiver'],
            'runtime.control_plane_cell' => 'central',
            'runtime.role_to_cell_map' => [$this->accountDatabase('receiver')->login => 'receiver'],
            'database.connections.receiver-owner' => $this->accountDatabase('receiver')->ownerConfig(),
            'database.connections.receiver' => $this->accountDatabase('receiver')->loginConfig(),
            'flex-tenancy.central_connection' => 'central',
            'flex-context.profile' => 'saas',
            'queue.failed.database' => 'central',
            'tenant.central_cache_stores' => ['central'],
            'cache.stores.central' => ['driver' => 'database', 'connection' => 'central', 'table' => 'cache'],
            'database.connections.central' => $this->accountDatabase('control')->ownerConfig(),
        ]);
    }

    public function test_grants_are_bound_to_the_verified_account_database_and_site_owner(): void
    {
        $database = $this->accountDatabase('receiver');
        $owner = DB::connection('receiver-owner');
        $database->installMarker($owner);
        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'central',
            '--path' => 'core/tenancy/database/migrations/root',
            '--force' => true,
        ]), Artisan::output());
        $account = $this->registerAccount($database);
        foreach ([
            'vendor/axiomasoft/azguard/database/migrations',
            'vendor/axiomasoft/azguard-audit/database/migrations',
            'core/identity/database/migrations',
            'packages/site/database/migrations',
        ] as $path) {
            self::assertSame(0, Artisan::call('migrate', [
                '--database' => 'receiver-owner',
                '--path' => $path,
                '--force' => true,
            ]), Artisan::output());
        }
        $owner->statement('GRANT SELECT ON users, site_sites, azg_panel_state, azg_storage_state, azg_subject_revisions,
            azg_role_grants, azg_permission_grants TO '.$database->login);

        $this->app->make(TenancyManager::class)->runFor($account, null, function () use ($database, $owner): void {
            DB::setDefaultConnection('receiver-owner');
            $site = $this->createSite('tenant-site');
            $owner->table('site_sites')->where('site_id', $site)->update(['account_id' => $database->accountId]);
            $staff = $this->createStaff();
            $binding = $this->app->make(PhysicalBinding::class);
            $execution = new ExecutionContext(
                installationId: $this->installationId,
                tenantId: $database->accountId,
                isolationMode: IsolationMode::Tenant,
                scope: new ScopeDimension($database->accountId, 'site', $site),
                locale: 'ru',
                channel: 'cli',
                restoreEpoch: $binding->restoreEpoch,
                appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
            );
            $contexts = $this->app->make(ContextStateHolder::class);
            $previous = $contexts->bind($execution);

            try {
                $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $site);
                $this->assertDatabaseHas('azg_role_grants', [
                    'panel' => 'admin',
                    'role' => 'owner',
                    'subject_type' => 'staff_user',
                    'subject_id' => $staff->id,
                    'tenant_key' => 'tenant:'.$database->accountId,
                    'context_key' => 'site:'.$site,
                ], 'receiver-owner');
                try {
                    $staff->inTenant(RecordContext::tenant(UuidV7::generate()))
                        ->grantPermission('cms.document.read', on: AssignmentScopeRef::of('site', $site));
                    self::fail('An explicit tenant must not override the admitted host.');
                } catch (TenantMismatchException) {
                    self::assertSame(0, $owner->table('azg_permission_grants')->count());
                }
                DB::setDefaultConnection('receiver');
                $checker = $this->app->make(AccessChecker::class);
                self::assertTrue($checker->allowed($staff, 'cms.document', 'read'));
                self::assertFalse($checker->allowed(Principal::staff($staff->id, UuidV7::generate()), 'cms.document', 'read'));

                $owner->table('site_sites')->where('site_id', $site)->update(['account_id' => UuidV7::generate()]);
                self::assertFalse($checker->allowed($staff, 'cms.document', 'read'));
                $owner->table('site_sites')->where('site_id', $site)->update(['account_id' => $database->accountId]);

                $owner->table('users')->where('id', $staff->id)->update(['is_active' => false]);
                self::assertFalse($checker->allowed($staff, 'cms.document', 'read'));
                $owner->table('users')->where('id', $staff->id)->update(['is_active' => true]);
                self::assertTrue($checker->allowed($staff, 'cms.document', 'read'));

                // Keep all data and grants intact. The same connection loses authority after a restore.
                $owner->table('public.tenant_binding')->update(['incarnation' => UuidV7::generate()]);
                self::assertFalse($checker->allowed($staff, 'cms.document', 'read'));
            } finally {
                $contexts->restore($previous);
                DB::setDefaultConnection('pgsql');
            }
        });
    }

    public function test_tenancy_and_wire_route_to_the_verified_account_database(): void
    {
        $runtime = $this->app->make(RuntimeOptions::class);
        self::assertSame(RuntimeTopology::Distributed, $runtime->topology);
        self::assertTrue($runtime->strictBackendAffinity);
        self::assertSame('central', $this->app->make(TenancyOptions::class)->centralConnection);
        self::assertInstanceOf(PartitionedPgOutboxDriver::class, $this->app->make(EventPublisherInterface::class));

        self::assertSame(0, Artisan::call('migrate', [
            '--database' => 'central',
            '--path' => 'core/tenancy/database/migrations/root',
            '--force' => true,
        ]), Artisan::output());
        self::assertTrue(DB::connection('central')->getSchemaBuilder()->hasTable('root_accounts'));
        $database = $this->accountDatabase('receiver');
        $account = $this->registerAccount($database);
        $owner = DB::connection('receiver-owner');
        $database->installMarker($owner);
        $owner->statement('CREATE EXTENSION IF NOT EXISTS ltree');
        foreach (['core/identity/database/migrations', 'core/foundation/database/migrations/tenant', 'core/tenancy/database/migrations/tenant'] as $path) {
            self::assertSame(0, Artisan::call('migrate', [
                '--database' => 'receiver-owner',
                '--path' => $path,
                '--force' => true,
            ]), Artisan::output());
        }
        self::assertTrue($owner->getSchemaBuilder()->hasTable('wsp_workspaces'));
        self::assertFalse(DB::connection('central')->getSchemaBuilder()->hasTable('wsp_workspaces'));
        self::assertFalse($owner->getSchemaBuilder()->hasTable('root_accounts'));

        $manager = $this->app->make(TenancyManager::class);
        self::assertFalse($manager->initialized());
        $manager->runFor($account, null, function () use ($manager, $database): void {
            $context = $manager->context();
            self::assertNotNull($context);
            self::assertSame($database->accountId, $context->id());
            $verifier = $this->app->make(PhysicalBindingVerifier::class);
            $physical = $this->app->make(PhysicalBinding::class);
            $verifier->verify($physical, $context, DB::connection('receiver'));
            try {
                $verifier->verify($physical, $context, DB::connection('central'));
                self::fail('A control database cannot act as the tenant.');
            } catch (ScopeStale) {
                self::assertTrue($manager->initialized());
            }
            self::assertSame($database->name, DB::connection('receiver')->scalar('SELECT current_database()'));

            $mount = sys_get_temp_dir().'/flex-'.UuidV7::generate();
            mkdir($mount.'/wire', 0700, true);
            try {
                $this->exerciseWire($database, $context, $mount);
            } finally {
                (new Filesystem)->deleteDirectory($mount);
            }
        });
        self::assertFalse($manager->initialized());

        try {
            $manager->initialize(new AccountRef(UuidV7::generate(), 'wrong', 'active', [], []));
            self::fail('A cell must never admit a second account.');
        } catch (ContextDenied) {
            self::assertFalse($manager->initialized());
        }
    }

    private function exerciseWire(AccountDatabase $database, TenantContext $context, string $mount): void
    {
        $scope = new ScopeContext(
            gucPrefix: 'cell',
            accountId: $database->accountId,
            incarnation: $database->binding->incarnation,
            scopeId: $this->siteId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$this->siteId],
            actorId: UuidV7::generate(),
            activeRoleId: UuidV7::generate(),
            searchPath: SchemaSearchPath::from('public'),
            activeRoleSlug: 'editor',
            binding: $database->binding,
        );
        $this->configureWire($database, $scope, $mount);

        $exec = new ExecutionContext(
            installationId: $this->installationId,
            tenantId: $database->accountId,
            isolationMode: IsolationMode::Tenant,
            scope: new ScopeDimension($database->accountId, 'site', $this->siteId),
            locale: 'ru',
            channel: 'api',
            restoreEpoch: $this->app->make(PhysicalBinding::class)->restoreEpoch,
            appId: ExecutionContext::defaultAppIdForInstallation($this->installationId),
        );
        $bus = $this->app->make(OperationBus::class);
        $owner = DB::connection('receiver-owner');
        $receiver = DB::connection('receiver');

        try {
            $bus->dispatch($this->draft($context, UuidV7::generate()), $exec);
            self::fail('A different principal must not be able to use the mounted grant.');
        } catch (TenantContextSwitchException) {
            self::assertSame(0, $owner->table('cms_wire_commands')->count());
        }

        $invocation = $this->draft($context, (string) $scope->actorId);
        $result = $bus->dispatch($invocation, $exec);
        self::assertFalse($result->replayed);
        self::assertSame('wire:receiver', JsonDocuments::map($result->metadata)['route']);
        $replay = $bus->dispatch($invocation, $exec);
        self::assertTrue($replay->replayed);
        self::assertSame($result->data->canonicalJson, $replay->data->canonicalJson);

        self::assertSame(1, $owner->table('cms_wire_commands')->count());
        self::assertSame(0, $receiver->table('cms_wire_commands')->count(), 'RLS ends with the admitted transaction');
        self::assertSame(1, $owner->table('integration.events')->count());
        self::assertSame(1, $owner->table('integration.deliveries')->where('consumer_name', 'editor')->count());
        self::assertSame(JsonDocuments::map($result->data)['eventId'], $owner->table('integration.events')
            ->where('account_id', $scope->accountId)->where('scope_id', $scope->scopeId)
            ->where('actor_id', $scope->actorId)->where('producer_cell', 'receiver')->value('event_id'));

        $owner->table('access.grants')->update(['policy_epoch' => 2]);
        try {
            $bus->dispatch($this->draft($context, (string) $scope->actorId), $exec);
            self::fail('A revoked editor grant must not produce an event.');
        } catch (ApiError $failure) {
            self::assertSame(409, $failure->status);
        }
        $owner->table('public.tenant_binding')->update(['recovery_generation' => UuidV7::generate()]);
        try {
            $bus->dispatch($invocation, $exec);
            self::fail('Even replay must reject a stale database binding.');
        } catch (ApiError $failure) {
            self::assertSame(403, $failure->status);
        }

        self::assertSame(1, $owner->table('cms_wire_commands')->count());
        self::assertSame(1, $owner->table('integration.events')->count());
        self::assertSame(0, $receiver->transactionLevel());
        self::assertNull($receiver->scalar("SELECT NULLIF(current_setting('cell.account_id', true), '')"));
    }

    private function configureWire(AccountDatabase $database, ScopeContext $scope, string $mount): void
    {
        $cache = $mount.'/flex-topology.php';
        self::assertSame(0, Artisan::call('flex:topology:compile', ['--output' => $cache, '--json' => true]), Artisan::output());
        $routes = CompiledTopologyRouteResolver::fromCacheFile($cache, RuntimeTopology::Distributed);
        self::assertSame('wire:receiver', $routes->resolve('cms.page.create_draft'));
        $this->app->instance(OperationRouteResolver::class, $routes);

        foreach (['issuer', 'receiver'] as $cell) {
            file_put_contents($mount.'/wire/'.$cell.'.json', json_encode([
                'active' => 'k1',
                'keys' => ['k1' => base64_encode(random_bytes(32))],
            ], JSON_THROW_ON_ERROR));
        }
        file_put_contents($mount.'/wire/worker-'.$scope->scopeId.'.json', json_encode([
            'issuer_cell' => 'issuer',
            'audience_cell' => 'receiver',
            'account_id' => $scope->accountId,
            'incarnation' => $scope->incarnation,
            'scope_id' => $scope->scopeId,
            'scope_mode' => $scope->scopeMode->value,
            'actor_id' => $scope->actorId,
            'active_role_id' => $scope->activeRoleId,
            'active_role_slug' => $scope->activeRoleSlug,
            'role_revision' => 1,
            'policy_epoch' => 1,
            'access_epoch' => 1,
            'org_epoch' => 1,
            'issued_at_unix_ms' => (int) floor(microtime(true) * 1000),
            'nonce' => bin2hex(random_bytes(16)),
            'hop_count' => 0,
        ], JSON_THROW_ON_ERROR));

        CellRuntimeBindings::register($this->app, 'issuer', ['receiver' => 'https://receiver.example.test'], $mount, 'X-Flex');
        $this->app->instance(ScopeContext::class, $scope);
        $roles = $this->app->make(OutboxRoleMap::class);
        self::assertSame([$database->login => 'receiver'], $roles->roleToCellMap);
        $owner = DB::connection('receiver-owner');
        $ddl = (new SchemaDdlBuilder)->buildInstallSql(
            config: new OutboxSchemaConfig,
            roleMap: new OutboxRoleMap($roles->roleToCellMap, publisherRoles: [$database->login]),
            anchorUtc: new DateTimeImmutable('now', new DateTimeZone('UTC')),
            daysBefore: 1,
            daysAhead: 1,
        );
        /** @var literal-string $ddl */
        $owner->unprepared($ddl);
        $headers = new WireHeaderConfig('X-Flex', 'receiver', ['central', 'issuer', 'receiver'], 'central', signatureSuffix: 'Context-Sig');
        $this->app->instance(WireTransportInterface::class, new WireReceiver(
            new WireProtocol($headers, new MountedWireKeys(new FileSecrets($mount.'/wire'))),
            DB::connection('receiver'),
            WireReceiver::install($owner, $database->login, $scope),
            $scope,
            $this->app->make(PgAccessEpochFence::class),
            $this->app->make(OutboxWriter::class),
            $this->app->make(EventPublisherInterface::class),
        ));
    }

    private function draft(TenantContext $context, string $actorId): OperationInvocation
    {
        $operation = $this->app->make(OperationRegistry::class)->find('v2', 'cms.page.create_draft');
        self::assertNotNull($operation);

        return new OperationInvocation(
            operation: $operation,
            context: new ClientInvocationContext(
                $context,
                Principal::staff($actorId, $context->id()),
                new InvocationMetadata(UuidV7::generate(), 'v2', $operation->id, $operation->method),
                'staff',
            ),
            input: JsonDocuments::capture(['slug' => 'home', 'title' => 'Home']),
            parameters: [],
            idempotencyKey: UuidV7::generate(),
        );
    }

    private function registerAccount(AccountDatabase $database): AccountRef
    {
        $central = DB::connection('central');
        $clusterId = UuidV7::generate();
        $identityId = UuidV7::generate();
        $central->table('root_clusters')->insert([
            'id' => $clusterId,
            'name' => $database->cluster,
            'pg_host_writer' => $database->ownerConfig()['host'],
            'pgbouncer_host' => $database->ownerConfig()['host'],
            'app_db_user' => $database->login,
        ]);
        $central->table('root_identities')->insert(['id' => $identityId, 'email' => 'owner@example.test']);
        $central->table('root_accounts')->insert([
            'id' => $database->accountId,
            'cluster_id' => $clusterId,
            'owner_identity_id' => $identityId,
            'db_name' => $database->name,
            'slug' => 'receiver',
            'status' => 'active',
            'template_version' => 1,
            'embedding_model' => 'test',
            'embedding_dim' => 1,
        ]);

        $accounts = $this->app->make(AccountRead::class);
        self::assertSame($identityId, $accounts->ownerIdentityId($database->accountId));
        $account = $accounts->find($database->accountId);
        self::assertNotNull($account);

        return $account;
    }
}
