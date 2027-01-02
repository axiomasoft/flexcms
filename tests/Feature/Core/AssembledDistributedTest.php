<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use App\Composition\Capability;
use App\Composition\Compositions;
use App\Composition\Edition;
use App\Composition\Tenancy\AccountAuthorizationServiceProvider;
use AzGuard\Exceptions\Changes\TenantMismatchException;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Access\Contracts\AccessChecker;
use Flex\Access\Data\RecordContext;
use Flex\Access\Principal;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\PhysicalBinding;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Runtime\Tenancy\CellTenantBinding;
use Flex\Runtime\Tenancy\CellTenantRuntimeFactory;
use Flex\Tenancy\Account\Contracts\AccountRead;
use Flex\Tenancy\Runtime\Contracts\AccountIsolationMapper;
use Flex\Tenancy\Runtime\Contracts\TenantBindingAuthority;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tenant\Contracts\Runtime\TenantRuntime;
use Tenant\Enums\IsolationMode;
use Tests\Support\Topology\AccountDatabase;
use Tests\Support\Topology\CellAccount;
use Tests\Support\Topology\TopologyTestCase;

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
            'runtime.topology' => RuntimeTopology::ModularBox->value,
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
