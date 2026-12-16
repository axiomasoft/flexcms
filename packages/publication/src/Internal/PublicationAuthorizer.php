<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;
use Illuminate\Support\Facades\DB;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

/**
 * Single C2 authorization gate for CMS Publication operations.
 * Denies by default; verifies active SiteScope, fresh staff membership, CoreX AccessChecker right,
 * and computes a deterministic permission version hash covering membership + role matrix + direct grants.
 */
final class PublicationAuthorizer
{
    public function assertAllowed(
        SiteScope $scope,
        Viewer $viewer,
        string $right = 'publish',
    ): SiteUser {
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $scope || app(Viewer::class) != $viewer) {
            throw new PublicationException('hidden', 404, 'SiteScope binding mismatch.');
        }

        try {
            app(ResolveSite::class)->assertCurrent($scope);
        } catch (Denied $e) {
            throw new PublicationException($e->getMessage(), $e->getCode() ?: 403, 'Site scope is no longer current.', previous: $e);
        }

        if (!app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())) {
            throw new PublicationException('forbidden', 403, 'Sites module is inactive.');
        }

        if ($viewer->kind() === ViewerKind::Guest) {
            throw new PublicationException('forbidden', 403, 'Guest cannot perform publication actions.');
        }

        try {
            if ($viewer != Viewer::authenticated($scope)) {
                throw new PublicationException('forbidden', 403, 'Viewer principal does not match authenticated site member.');
            }
        } catch (Denied $e) {
            throw new PublicationException($e->getMessage(), $e->getCode() ?: 403, 'Membership verification failed.', previous: $e);
        }

        $principal = auth()->user();
        if (!$principal instanceof SiteUser || $principal->scope != $scope) {
            throw new PublicationException('forbidden', 403, 'Authenticated principal does not belong to current site.');
        }

        $checker = app(AccessChecker::class);
        if (!$checker->allowed($principal, SitesModule::NODE, $right)) {
            throw new PublicationException('forbidden', 403, "Right '{$right}' is denied for principal.");
        }

        return $principal;
    }

    /**
     * Locks site membership and role rows in deterministic C2/T10 order inside an active transaction,
     * then re-asserts authorization and returns the current permission version digest.
     */
    public function lockAndVerify(SiteScope $scope, Viewer $viewer, string $right = 'publish'): array
    {
        $principal = $this->assertAllowed($scope, $viewer, $right);
        $subjectId = $principal->principalId();
        $keyCols = $scope->key()->columns();

        DB::table('sit_sites')->where($keyCols)->sharedLock()->first();
        $member = DB::table('sit_users')
            ->where($keyCols)
            ->where('subject_id', $subjectId)
            ->where('version', $viewer->version)
            ->whereNull('revoked_at')
            ->sharedLock()
            ->first(['subject_id', 'version']);
        if ($member === null) {
            throw new PublicationException('membership', 403, 'Membership revoked or version changed.');
        }

        $subject = ['principal_type' => 'user', 'principal_id' => $subjectId];
        $roleIds = DB::table('aut_role_assignments')
            ->where($subject)
            ->orderBy('role_id')
            ->sharedLock()
            ->pluck('role_id')
            ->all();

        $matrix = DB::table('aut_role_matrix')
            ->whereIn('role_id', $roleIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $roleIds)
            ->where('entity_key', SitesModule::NODE)
            ->orderBy('role_id')
            ->orderBy('action')
            ->sharedLock()
            ->get(['role_id', 'action', 'scope'])
            ->map(static fn ($r): array => ['role_id' => (string) $r->role_id, 'action' => (string) $r->action, 'scope' => (string) $r->scope])
            ->all();

        $direct = DB::table('aut_direct_grants')
            ->where($subject)
            ->orderBy('permission_key')
            ->sharedLock()
            ->pluck('permission_key')
            ->all();

        // Re-check AccessChecker after acquiring shared locks on auth tables.
        $principal = $this->assertAllowed($scope, $viewer, $right);

        $permVersion = CanonicalJson::hash([
            'memberVersion' => (int) $member->version,
            'roles' => array_values($roleIds),
            'matrix' => $matrix,
            'direct' => array_values($direct),
            'right' => $right,
        ]);

        return [
            'principal' => $principal,
            'permissionVersion' => $permVersion,
        ];
    }

    public function snapshotPermissionVersion(SiteScope $scope, Viewer $viewer, string $right = 'publish'): string
    {
        $principal = $this->assertAllowed($scope, $viewer, $right);
        $subjectId = $principal->principalId();
        $keyCols = $scope->key()->columns();

        $member = DB::table('sit_users')
            ->where($keyCols)
            ->where('subject_id', $subjectId)
            ->whereNull('revoked_at')
            ->first(['subject_id', 'version']);
        if ($member === null || (int) $member->version !== $viewer->version) {
            throw new PublicationException('membership', 403, 'Membership revoked or version changed.');
        }

        $subject = ['principal_type' => 'user', 'principal_id' => $subjectId];
        $roleIds = DB::table('aut_role_assignments')
            ->where($subject)
            ->orderBy('role_id')
            ->pluck('role_id')
            ->all();

        $matrix = DB::table('aut_role_matrix')
            ->whereIn('role_id', $roleIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $roleIds)
            ->where('entity_key', SitesModule::NODE)
            ->orderBy('role_id')
            ->orderBy('action')
            ->get(['role_id', 'action', 'scope'])
            ->map(static fn ($r): array => ['role_id' => (string) $r->role_id, 'action' => (string) $r->action, 'scope' => (string) $r->scope])
            ->all();

        $direct = DB::table('aut_direct_grants')
            ->where($subject)
            ->orderBy('permission_key')
            ->pluck('permission_key')
            ->all();

        return CanonicalJson::hash([
            'memberVersion' => (int) $member->version,
            'roles' => array_values($roleIds),
            'matrix' => $matrix,
            'direct' => array_values($direct),
            'right' => $right,
        ]);
    }
}
