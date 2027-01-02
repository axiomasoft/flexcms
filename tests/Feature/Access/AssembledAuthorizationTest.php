<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use AzGuard\AzGuard;
use AzGuard\Contracts\Scopes\ProvidesAccessScope;
use AzGuard\Kernel\Identity\AccessScope;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use AzGuard\Kernel\Identity\TenantRef;
use Flex\Access\Contracts\AccessDecider;
use Flex\Access\Data\AccessDecision;
use Flex\Access\Laravel\AgentPrincipalIdentity;
use Flex\Access\Laravel\ScopeResolver;
use Flex\Access\Principal;
use Flex\Extensions\ExtensionsModule;
use Flex\Forms\FormsModule;
use Flex\Foundation\Context\Contracts\Principal as PrincipalContract;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Flex\Identity\Tokens\AgentTokenStore;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use stdClass;
use Tests\Support\AssembledAppTestCase;
use Tests\Support\TestEnvironment;

/**
 * Runs the real AccessChecker of the assembled application against stored AzGuard grants.
 * Pin the stored identifiers independently of the mapper shared by grants and checks.
 */
final class AssembledAuthorizationTest extends AssembledAppTestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function checksMadeByModules(): iterable
    {
        yield 'content' => ['cms.document', 'write', 'cms.document.write'];
        yield 'publication' => ['cms.publication', 'publish', 'cms.publication.publish'];
        yield 'media' => ['media.asset', 'upload_svg', 'media.asset.upload_svg'];
        yield 'seo' => ['seo.meta', 'edit', 'seo.meta.edit'];
        yield 'forms' => [FormsModule::ENTITY_SUBMISSION, 'submissions.read', 'submissions.read'];
        yield 'extensions' => [ExtensionsModule::ENTITY_KEY, 'extensions.install', 'extensions.install'];
    }

    #[DataProvider('checksMadeByModules')]
    public function test_a_stored_grant_opens_exactly_the_check_the_module_makes(string $entity, string $action, string $permission): void
    {
        $staff = $this->createStaff();
        $reference = Principal::staff($staff->id, $this->installationId);
        $this->enterSite($this->siteId);

        self::assertSame(AccessDecision::Deny, $this->decide($staff, $entity, $action));

        $this->app->make(AzGuard::class)->panel('admin')->for($staff)
            ->grantPermission($permission, on: AssignmentScopeRef::of('site', $this->siteId));

        $this->assertDatabaseHas('azg_permission_grants', [
            'panel' => 'admin',
            'permission' => $permission,
            'subject_type' => 'staff_user',
            'subject_id' => $staff->id,
            'tenant_key' => 'global',
            'context_key' => 'site:'.$this->siteId,
        ]);

        self::assertSame(AccessDecision::Allow, $this->decide($staff, $entity, $action), 'signed-in staff model');
        self::assertSame(AccessDecision::Allow, $this->decide($reference, $entity, $action), 'staff referenced by id');
        DB::transaction(fn () => self::assertSame(AccessDecision::Allow, $this->decide($staff, $entity, $action), 're-check inside the operation transaction'));

        $this->enterSite($this->createSite('other'));
        self::assertSame(AccessDecision::Deny, $this->decide($staff, $entity, $action), 'grant must not reach another site');
    }

    public function test_grants_share_the_active_handle_across_commands_and_read_only_queries(): void
    {
        $staff = $this->createStaff();
        $this->enterSite($this->siteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($staff, $this->siteId);

        // A switch after boot mirrors the move from installer credentials to the runtime login.
        $this->app['config']->set('database.connections.runtime', ['search_path' => self::SCHEMA] + TestEnvironment::pgConnectionConfig());
        DB::setDefaultConnection('runtime');
        $connection = DB::connection();
        $locks = 0;
        DB::listen(static function (QueryExecuted $query) use ($connection, &$locks): void {
            if (str_contains($query->sql, 'azg_panel_state')) {
                self::assertSame($connection->getPdo(), $query->connection->getPdo());
                if (str_contains(strtolower($query->sql), 'for share')) {
                    $locks++;
                }
            }
        });

        DB::transaction(function () use ($staff): void {
            self::assertSame(AccessDecision::Allow, $this->decide($staff, 'cms.document', 'write'));
        });
        self::assertGreaterThan(0, $locks);
        $locks = 0;

        DB::transaction(function () use ($staff): void {
            DB::statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            self::assertSame(AccessDecision::Allow, $this->decide($staff, 'cms.document', 'read'));
        });
        self::assertSame(0, $locks);
    }

    public function test_delegation_preserves_token_abilities_and_tenant_for_model_and_wrapped_principals(): void
    {
        $owner = $this->createStaff();
        $this->enterSite($this->siteId);
        $this->app->make(AdminOwnerGrant::class)->grantSiteOwner($owner, $this->siteId);

        $tokens = $this->app->make(AgentTokenStore::class);
        $issued = $tokens->issue($this->installationId, $owner, 'reader', abilities: ['cms.document.read']);
        $agent = $tokens->authenticate($issued->plainTextToken, $this->installationId, $this->installationId);
        self::assertInstanceOf(Principal::class, $agent);
        foreach ([$agent, new AgentPrincipalIdentity($agent)] as $principal) {
            self::assertSame(AccessDecision::Allow, $this->decide($principal, 'cms.document', 'read'));
            self::assertSame(AccessDecision::Deny, $this->decide($principal, 'cms.document', 'write'));
        }

        $wrongTenant = Principal::staff($owner->principalId(), (string) Str::uuid7());
        self::assertSame(AccessDecision::Deny, $this->decide($wrongTenant, 'cms.document', 'read'));

        DB::table('idn_agent_tokens')->where('id', $agent->id)->update(['abilities' => '["*",false]']);
        self::assertNull($tokens->authenticate($issued->plainTextToken, $this->installationId));
    }

    public function test_a_denied_visibility_query_cannot_leak_an_existing_or_branch(): void
    {
        $staff = $this->createStaff();
        $this->enterSite($this->siteId);
        $principal = Principal::apiKey('limited', $this->installationId);
        $query = StaffUser::query()->whereKey($staff->id)->orWhere('id', (string) Str::uuid7());
        $visible = $this->app->make(ScopeResolver::class)->apply($query, $principal, 'cms.document', 'read');

        self::assertNull($visible->first());
    }

    public function test_deactivated_staff_is_denied_before_grants_are_consulted(): void
    {
        $staff = $this->createStaff();
        $this->enterSite($this->siteId);
        $this->app->make(AzGuard::class)->panel('admin')->for($staff)
            ->grantPermission('cms.document.write', on: AssignmentScopeRef::of('site', $this->siteId));

        $staff->forceFill(['is_active' => false])->save();

        self::assertSame(AccessDecision::Deny, $this->decide($staff, 'cms.document', 'write'));
        self::assertSame(AccessDecision::Deny, $this->decide(Principal::staff($staff->id), 'cms.document', 'write'));
    }

    public function test_a_batch_keeps_the_order_and_the_answer_of_every_record(): void
    {
        $staff = $this->createStaff();
        $this->enterSite($this->siteId);
        $decider = $this->app->make(AccessDecider::class);
        $own = new readonly class(AccessScope::in(TenantRef::global(), AssignmentScopeRef::of('site', $this->siteId))) implements ProvidesAccessScope
        {
            public function __construct(private AccessScope $scope) {}

            public function azguardScope(): AccessScope
            {
                return $this->scope;
            }
        };
        $foreign = new ($own::class)(AccessScope::in(TenantRef::global(), AssignmentScopeRef::of('site', 'another-site')));
        $records = [$foreign, $own, new stdClass, $foreign, $own];

        self::assertSame([], $decider->decideMany($staff, 'cms.document', 'write', []));
        foreach ([false, true] as $granted) {
            if ($granted) {
                $this->app->make(AzGuard::class)->panel('admin')->for($staff)
                    ->grantPermission('cms.document.write', on: AssignmentScopeRef::of('site', $this->siteId));
            }
            $this->app->forgetScopedInstances();
            $decider = $this->app->make(AccessDecider::class);
            $single = array_map(static fn (object $record): AccessDecision => $decider->decide($staff, 'cms.document', 'write', $record), $records);
            $answer = $granted ? AccessDecision::Allow : AccessDecision::Deny;
            self::assertSame([AccessDecision::NotFound, $answer, $answer, AccessDecision::NotFound, $answer], $single);
            self::assertSame($single, $decider->decideMany($staff, 'cms.document', 'write', $records));
        }
        self::assertSame(
            array_fill(0, 5, AccessDecision::NotFound),
            $decider->decideMany($staff, 'cms.document', 'undeclared', $records),
        );
    }

    public function test_undeclared_permission_is_not_found(): void
    {
        $this->enterSite($this->siteId);

        self::assertSame(AccessDecision::NotFound, $this->decide($this->createStaff(), 'cms.document', 'undeclared'));
    }

    public function test_site_owner_role_opens_all_module_checks_idempotently_and_respects_site_and_active_flag(): void
    {
        $staff = $this->createStaff();
        $otherSite = $this->createSite('other-owner-site');
        $ownerGrant = $this->app->make(AdminOwnerGrant::class);

        $ownerGrant->grantSiteOwner($staff, $this->siteId);
        $ownerGrant->grantSiteOwner($staff, $this->siteId);

        self::assertSame(1, DB::table('azg_role_grants')->where('role', 'owner')->count());

        $this->enterSite($this->siteId);
        foreach (self::checksMadeByModules() as [$entity, $action]) {
            self::assertSame(AccessDecision::Allow, $this->decide($staff, $entity, $action), "owner must be allowed {$entity}.{$action}");
        }

        $this->enterSite($otherSite);
        self::assertSame(AccessDecision::Deny, $this->decide($staff, 'cms.document', 'write'), 'owner grant must not reach another site');

        $staff->forceFill(['is_active' => false])->save();
        $this->enterSite($this->siteId);
        self::assertSame(AccessDecision::Deny, $this->decide($staff, 'cms.document', 'write'), 'deactivated owner must be denied');
    }

    private function decide(PrincipalContract $principal, string $entity, string $action): AccessDecision
    {
        $this->app->forgetScopedInstances();

        return $this->app->make(AccessDecider::class)->decide($principal, $entity, $action);
    }
}
