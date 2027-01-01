<?php

declare(strict_types=1);

namespace Tests\Feature\Core;

use Flex\Foundation\Config\Data\RuntimeOptions;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Data\Laravel\JsonDocuments;
use Flex\Foundation\Invocation\Data\InvocationMetadata;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Kernel\Database\RlsPolicyBuilder;
use Flex\Kernel\Database\TenantContextSwitchException;
use Flex\Kernel\Identifiers\UuidV7;
use Flex\Kernel\Runtime\RuntimeTopology;
use Flex\Kernel\Scope\SchemaSearchPath;
use Flex\Kernel\Scope\ScopeContext;
use Flex\Kernel\Scope\ScopeMode;
use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Definition\Enums\OperationMode;
use Flex\Operations\Exceptions\TopologyRouteUnavailableException;
use Flex\Operations\Invocation\Data\ClientInvocationContext;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Flex\Operations\OperationBus;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Topology\BoxRecords;
use Tests\Support\Topology\TopologyTestCase;

final class AssembledModularBoxTest extends TopologyTestCase
{
    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::ensureModuleRegistry();
    }

    protected function configureAssembledApplication(Repository $config): void
    {
        $config->set([
            'runtime.topology' => RuntimeTopology::ModularBox->value,
            'database.connections.pgsql' => ['search_path' => self::SCHEMA] + $this->accountDatabase('issuer')->ownerConfig(),
            'database.connections.box' => $this->accountDatabase('issuer')->loginConfig(self::SCHEMA),
        ]);
    }

    public function test_operation_bus_enforces_the_admitted_role_and_scope_in_postgres(): void
    {
        $options = $this->app->make(RuntimeOptions::class);
        self::assertSame(RuntimeTopology::ModularBox, $options->topology);
        self::assertSame(1, $options->pmMaxRequests);
        self::assertSame(0, Artisan::call('migrate', ['--path' => 'packages/content/database/migrations/tenant', '--force' => true]), Artisan::output());
        $this->accountDatabase('issuer')->createContentRole();
        $this->accountDatabase('issuer')->installMarker(DB::connection());
        $this->enterSite($this->siteId);
        $actor = $this->createStaff();
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($actor, $this->siteId);
        $exec = $this->app->make(ExecutionContext::class);
        $other = UuidV7::generate();
        DB::statement('CREATE TABLE box_records (account_id uuid NOT NULL, scope_id uuid NOT NULL, title text NOT NULL)');
        DB::table('box_records')->insert([
            ['account_id' => $exec->tenantId, 'scope_id' => $this->siteId, 'title' => 'own'],
            ['account_id' => $exec->tenantId, 'scope_id' => $other, 'title' => 'other-scope'],
            ['account_id' => UuidV7::generate(), 'scope_id' => $this->siteId, 'title' => 'other-account'],
        ]);
        DB::statement('GRANT USAGE ON SCHEMA '.self::SCHEMA.' TO cms_runtime, '.$this->accountDatabase('issuer')->login);
        DB::statement('GRANT SELECT ON users, site_sites TO cms_runtime');
        DB::statement('GRANT SELECT ON users TO '.$this->accountDatabase('issuer')->login);
        $this->grantAuthorityReads();
        foreach (['cms_documents', 'cms_drafts', 'cms_revisions'] as $table) {
            (new RlsPolicyBuilder(DB::connection(), self::SCHEMA))
                ->forTable($table)
                ->forRuntimeRoles(['cms_runtime'])
                ->accountScoped('installation_id', 'box.account_id')
                ->scoped('site_id', 'box.scope_id', 'box.visible_scope_ids', 'box.scope_mode')
                ->applyToTable();
        }
        (new RlsPolicyBuilder(DB::connection(), self::SCHEMA))
            ->forTable('box_records')
            ->forRuntimeRoles(['cms_runtime'])
            ->accountScoped('account_id', 'box.account_id')
            ->scoped('scope_id', 'box.scope_id', 'box.visible_scope_ids', 'box.scope_mode')
            ->applyToTable();
        self::assertTrue(DB::scalar("SELECT relrowsecurity AND relforcerowsecurity FROM pg_class WHERE oid = 'box_records'::regclass"));

        DB::setDefaultConnection('box');
        $this->assertAuthorityLockIsReadOnly();
        $bus = $this->app->make(OperationBus::class);
        $query = $this->invocation($actor);
        try {
            $bus->dispatch($query, $exec);
            self::fail('An unbound box must not execute a local operation.');
        } catch (TopologyRouteUnavailableException $e) {
            self::assertSame(503, $e->status);
        }

        $this->app->instance(ScopeContext::class, $this->scope($actor, $other));
        try {
            $bus->dispatch($query, $exec);
            self::fail('A different scope must be rejected before the handler runs.');
        } catch (TenantContextSwitchException) {
            self::assertSame(0, DB::transactionLevel());
        }

        $this->app->instance(ScopeContext::class, $this->scope($actor, $this->siteId));
        $status = Artisan::call('flex:op:run', [
            'operation' => 'cms.page.list',
            '--principal-id' => $actor->principalId(),
            '--json' => true,
        ]);
        $json = Artisan::output();
        self::assertSame(0, $status, $json);
        self::assertStringContainsString($this->siteId, $json);
        $this->assertTransactionReleased();

        $data = JsonDocuments::map($bus->dispatch($query, $exec)->data);
        self::assertSame('cms_runtime', $data['role']);
        self::assertSame($this->accountDatabase('issuer')->login, $data['login']);
        self::assertTrue($data['rls']);
        self::assertSame('repeatable read', $data['isolation']);
        self::assertSame('on', $data['readOnly']);
        self::assertIsString($data['plan']);
        self::assertStringContainsString('InitPlan', $data['plan']);
        self::assertSame(['own'], $data['titles']);
        $this->assertTransactionReleased();

        try {
            $bus->dispatch($this->invocation($actor, $other), $exec);
            self::fail('RLS WITH CHECK must refuse a write into another scope.');
        } catch (QueryException $e) {
            self::assertSame('42501', $e->getCode());
            self::assertStringContainsString('row-level security', $e->getMessage());
        }
        $this->assertTransactionReleased();
        $allowed = $bus->dispatch($this->invocation($actor, $this->siteId), $exec);
        $written = JsonDocuments::map($allowed->data);
        self::assertSame('read committed', $written['isolation']);
        self::assertSame('off', $written['readOnly']);
        self::assertSame(['own', 'written'], $written['titles']);
        $this->assertTransactionReleased();
    }

    private function grantAuthorityReads(): void
    {
        DB::statement('GRANT SELECT ON azg_panel_state, azg_storage_state, azg_subject_revisions, azg_permission_grants, azg_role_grants TO cms_runtime');
        // PostgreSQL requires UPDATE on a column for FOR SHARE. The policy admits the lock and rejects every new row version.
        DB::statement('GRANT UPDATE(panel) ON azg_panel_state TO cms_runtime');
        DB::statement('ALTER TABLE azg_panel_state ENABLE ROW LEVEL SECURITY');
        DB::statement('ALTER TABLE azg_panel_state FORCE ROW LEVEL SECURITY');
        DB::statement("CREATE POLICY panel_read ON azg_panel_state FOR SELECT TO cms_runtime USING (panel = 'admin')");
        DB::statement("CREATE POLICY panel_lock ON azg_panel_state FOR UPDATE TO cms_runtime USING (panel = 'admin') WITH CHECK (false)");
    }

    private function assertAuthorityLockIsReadOnly(): void
    {
        try {
            DB::transaction(static function (): never {
                DB::statement('SET LOCAL ROLE cms_runtime');
                self::assertSame('admin', DB::scalar("SELECT panel FROM azg_panel_state WHERE panel = 'admin' FOR SHARE"));
                DB::statement("UPDATE azg_panel_state SET panel = 'another' WHERE panel = 'admin'");
                self::fail('A module role must never change AzGuard state.');
            });
        } catch (QueryException $e) {
            self::assertSame('42501', $e->getCode());
            self::assertStringContainsString('row-level security', $e->getMessage());
        }
    }

    private function assertTransactionReleased(): void
    {
        self::assertSame(0, DB::transactionLevel());
        self::assertSame($this->accountDatabase('issuer')->login, DB::scalar('SELECT current_user'));
        self::assertNull(DB::scalar("SELECT NULLIF(current_setting('box.scope_id', true), '')"));
    }

    private function scope(StaffUser $actor, string $scopeId): ScopeContext
    {
        return new ScopeContext(
            gucPrefix: 'box',
            accountId: $this->installationId,
            incarnation: $this->accountDatabase('issuer')->binding->incarnation,
            scopeId: $scopeId,
            scopeMode: ScopeMode::Scoped,
            visibleScopeIds: [$scopeId],
            actorId: $actor->principalId(),
            activeRoleId: null,
            searchPath: SchemaSearchPath::from(self::SCHEMA),
            binding: $this->accountDatabase('issuer')->binding,
        );
    }

    private function invocation(StaffUser $actor, ?string $writeTo = null): OperationInvocation
    {
        $operation = new Operation(
            module: 'flexcms/content',
            id: 'cms.records.inspect',
            version: 'v2',
            method: $writeTo === null ? 'GET' : 'POST',
            path: $writeTo === null ? '/records' : '/records/{writeTo}',
            ability: $writeTo === null ? 'cms.document.read' : 'cms.document.write',
            handler: BoxRecords::class,
            requestSchema: JsonDocuments::capture(['type' => 'object']),
            responseSchema: JsonDocuments::capture(['type' => 'object']),
            inputRules: [],
            successStatus: 200,
            mode: $writeTo === null ? OperationMode::Query : OperationMode::Command,
        );

        return new OperationInvocation(
            operation: $operation,
            context: new ClientInvocationContext(
                new TenantContext(new AccountRef($this->installationId, 'main', 'active', [], []), boxed: true),
                $actor,
                new InvocationMetadata(UuidV7::generate(), 'v2', $operation->id, $operation->method, UuidV7::generate(), 'application/json'),
                'staff',
            ),
            input: JsonDocuments::capture([]),
            parameters: $writeTo === null ? [] : ['writeTo' => $writeTo],
            idempotencyKey: null,
            clientId: 'staff',
        );
    }
}
