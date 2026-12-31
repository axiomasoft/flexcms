<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use AzGuard\AzGuard;
use AzGuard\Kernel\Identity\AssignmentScopeRef;
use Flex\Access\Contracts\AccessDecider;
use Flex\Access\Data\AccessDecision;
use Flex\Access\Principal;
use Flex\Extensions\ExtensionsModule;
use Flex\Forms\FormsModule;
use Flex\Identity\AzGuard\AdminOwnerGrant;
use Flex\Identity\Models\StaffUser;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AssembledAppTestCase;

/**
 * Runs the real AccessChecker of the assembled application against stored AzGuard grants.
 * Every other suite replaces the checker, so only this one notices when the permission catalog,
 * the subject identity or the scope of a grant drift apart.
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

        self::assertSame(AccessDecision::Allow, $this->decide($staff, $entity, $action), 'signed-in staff model');
        self::assertSame(AccessDecision::Allow, $this->decide($reference, $entity, $action), 'staff referenced by id');
        DB::transaction(fn () => self::assertSame(AccessDecision::Allow, $this->decide($staff, $entity, $action), 're-check inside the operation transaction'));

        $this->enterSite($this->createSite('other'));
        self::assertSame(AccessDecision::Deny, $this->decide($staff, $entity, $action), 'grant must not reach another site');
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

    private function decide(StaffUser|Principal $principal, string $entity, string $action): AccessDecision
    {
        $this->app->forgetScopedInstances();

        return $this->app->make(AccessDecider::class)->decide($principal, $entity, $action);
    }
}
