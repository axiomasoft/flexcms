<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Internal;

use CoreX\Access\Contracts\AccessChecker;
use CoreX\Access\Enums\Scope;
use CoreX\Context\Contracts\TenantContextResolver;
use FlexCMS\Content\Documents\PageBody;
use FlexCMS\Content\Documents\Revision;
use FlexCMS\Publication\Exceptions\PublicationException;
use FlexCMS\Sites\ActionRequest;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Authorize;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Node;
use FlexCMS\Sites\ResolveSite;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use FlexCMS\Sites\Viewer;
use FlexCMS\Sites\ViewerKind;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Packman\Modules\Contracts\Registry\ModuleRegistry;

/**
 * Single C2 authorization gate for CMS Publication operations (T11-R1-03 & T11-R1-04).
 * - Denies by default; verifies active SiteScope, fresh staff membership, CoreX AccessChecker right,
 *   and per-document ownership / restricted scope enforcement (Scope::Own / Dept / DeptTree).
 * - Verifies bound SiteScope, Viewer, and active site/module context for PHP public readers & workers.
 */
final class PublicationAuthorizer
{
    public function assertAllowed(
        SiteScope $scope,
        Viewer $viewer,
        string $right = 'publish',
    ): SiteUser {
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $scope || !app()->bound(Viewer::class) || app(Viewer::class) != $viewer) {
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
     * Enforces per-document authorization for every affected revision (T11-R1-03):
     * - Consults CoreX AccessChecker::canOnRecord for matching sit_nodes records.
     * - Inspects raw aut_role_matrix scope & aut_direct_grants so restricted scopes (Scope::Own,
     *   Scope::Dept, Scope::DeptTree) are NEVER silently widened to Scope::Account.
     * - Under Scope::Own, every affected document MUST belong to the principal (authorId === principalId).
     * - Under Dept / DeptTree (no supported record mapping), fails closed with 403.
     *
     * @param list<Revision> $affectedRevisions
     */
    public function assertDocumentsAllowed(
        SiteScope $scope,
        Viewer $viewer,
        array $affectedRevisions,
        string $right = 'publish',
    ): SiteUser {
        $principal = $this->assertAllowed($scope, $viewer, $right);
        $subjectId = $principal->principalId();
        $checker = app(AccessChecker::class);

        $hasDirectGrant = $this->hasDirectGrant($subjectId, $right);
        $rawScope = $hasDirectGrant ? Scope::Account : $this->resolveRawMatrixScope($subjectId, $right);

        if ($rawScope === Scope::None) {
            throw new PublicationException('forbidden', 403, "Right '{$right}' has Scope::None for principal.");
        }

        if ($rawScope === Scope::Dept || $rawScope === Scope::DeptTree) {
            throw new PublicationException(
                'forbidden',
                403,
                "Restricted scope '{$rawScope->value}' has no supported document record mapping; denied.",
                ['right' => $right, 'scope' => $rawScope->value],
            );
        }

        foreach ($affectedRevisions as $rev) {
            $nodeId = $rev->key->document->nodeId;
            $locale = $rev->key->document->locale;

            // Check CoreX record-level decision on sit_nodes when mapped.
            $siteNode = $this->findSiteNode($scope, $nodeId, $rev->body instanceof PageBody ? $rev->body->slug : null);
            if ($siteNode !== null && !$checker->canOnRecord($principal, $right, $siteNode)) {
                throw new PublicationException(
                    'forbidden',
                    403,
                    "Access denied by record policy for document '{$nodeId}' ({$locale}).",
                    ['nodeId' => $nodeId, 'locale' => $locale, 'right' => $right],
                );
            }

            if ($rawScope === Scope::Own) {
                if ($rev->authorId === '' || $rev->authorId !== $subjectId) {
                    throw new PublicationException(
                        'forbidden',
                        403,
                        "Document '{$nodeId}' ({$locale}) is outside principal's Scope::Own.",
                        ['nodeId' => $nodeId, 'locale' => $locale, 'right' => $right, 'scope' => Scope::Own->value],
                    );
                }
            }
        }

        return $principal;
    }

    /**
     * Validates active bound context (SiteScope, Viewer, ResolveSite, ModuleRegistry, operation)
     * on PHP public-read entrypoints (T11-R1-04).
     */
    public function assertPublicReadContext(SiteScope $scope, Viewer $viewer): void
    {
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $scope || !app()->bound(Viewer::class) || app(Viewer::class) != $viewer) {
            throw new PublicationException('hidden', 404, 'SiteScope or Viewer binding mismatch.');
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
            $decision = app(Authorize::class)->handle(
                $scope,
                $viewer,
                new ActionRequest('pages', 'read_public', ['slug', 'title']),
            );
            if (!$decision->allowed) {
                throw new PublicationException(
                    $decision->reason ?: 'hidden',
                    $decision->reason === 'hidden' ? 404 : 403,
                    'Public read operation denied for guest viewer.',
                );
            }

            return;
        }

        if ($viewer->kind() === ViewerKind::Job) {
            throw new PublicationException('forbidden', 403, 'Job viewer cannot execute interactive public page read.');
        }

        try {
            if ($viewer != Viewer::authenticated($scope)) {
                throw new PublicationException('forbidden', 403, 'Authenticated viewer does not match current site.');
            }
        } catch (Denied $e) {
            throw new PublicationException($e->getMessage(), $e->getCode() ?: 403, 'Membership verification failed.', previous: $e);
        }
    }

    /**
     * Validates active bound context for background warming worker (T11-R1-04).
     */
    public function assertWorkerContext(SiteScope $scope, Viewer $viewer): void
    {
        if (!app()->bound(SiteScope::class) || app(SiteScope::class) != $scope || !app()->bound(Viewer::class) || app(Viewer::class) != $viewer) {
            throw new PublicationException('hidden', 404, 'Worker SiteScope or Viewer binding mismatch.');
        }

        try {
            app(ResolveSite::class)->assertCurrent($scope);
        } catch (Denied $e) {
            throw new PublicationException($e->getMessage(), $e->getCode() ?: 403, 'Worker site scope is no longer current.', previous: $e);
        }

        if (!app(ModuleRegistry::class)->isActive(SitesModule::owner(), app(TenantContextResolver::class)->current())) {
            throw new PublicationException('forbidden', 403, 'Sites module is inactive.');
        }

        if ($viewer->kind() === ViewerKind::Guest) {
            throw new PublicationException('forbidden', 403, 'Guest viewer cannot execute cache warm job.');
        }

        if ($viewer->kind() !== ViewerKind::Job) {
            try {
                if ($viewer != Viewer::authenticated($scope)) {
                    throw new PublicationException('forbidden', 403, 'Worker viewer does not match authenticated principal.');
                }
            } catch (Denied $e) {
                throw new PublicationException($e->getMessage(), $e->getCode() ?: 403, 'Worker membership verification failed.', previous: $e);
            }
        }
    }

    /**
     * Locks site membership and role rows in deterministic C2/T10 order inside an active transaction,
     * then re-asserts authorization and returns the current permission version digest.
     *
     * @return array{principal: SiteUser, permissionVersion: string}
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

    private function hasDirectGrant(string $subjectId, string $right): bool
    {
        $now = now()->format('Y-m-d H:i:s.uP');
        $suffix = '.'.SitesModule::NODE.'.'.$right;

        $keys = DB::table('aut_direct_grants')
            ->where('principal_type', 'user')
            ->where('principal_id', $subjectId)
            ->where(static function ($q) use ($now): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->pluck('permission_key')
            ->all();

        foreach ($keys as $key) {
            if (is_string($key) && (str_ends_with($key, $suffix) || $key === SitesModule::NODE.'.'.$right)) {
                return true;
            }
        }

        return false;
    }

    private function resolveRawMatrixScope(string $subjectId, string $right): Scope
    {
        $now = now()->format('Y-m-d H:i:s.uP');
        $roleIds = DB::table('aut_role_assignments')
            ->whereIn('role_id', DB::table('aut_roles')->select('id')->whereNull('deleted_at'))
            ->where('principal_type', 'user')
            ->where('principal_id', $subjectId)
            ->where(static function ($q) use ($now): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->pluck('role_id')
            ->all();

        if ($roleIds === []) {
            return Scope::None;
        }

        $scopes = DB::table('aut_role_matrix')
            ->whereIn('role_id', $roleIds)
            ->where('entity_key', SitesModule::NODE)
            ->where('action', $right)
            ->whereNull('context_type')
            ->pluck('scope')
            ->all();

        $winner = Scope::None;
        foreach ($scopes as $raw) {
            if (!is_string($raw)) {
                continue;
            }
            $candidate = Scope::from($raw);
            if ($candidate->weight() > $winner->weight()) {
                $winner = $candidate;
            }
        }

        return $winner;
    }

    private function findSiteNode(SiteScope $scope, string $nodeId, ?string $slug): ?Node
    {
        if (Str::isUuid($nodeId)) {
            $found = Node::query()->where($scope->key()->columns())->where('id', $nodeId)->first();
            if ($found !== null) {
                return $found;
            }
        }
        if ($slug !== null && $slug !== '') {
            return Node::query()->where($scope->key()->columns())->where('slug', $slug)->first();
        }

        return Node::query()->where($scope->key()->columns())->where('slug', $nodeId)->first();
    }
}
