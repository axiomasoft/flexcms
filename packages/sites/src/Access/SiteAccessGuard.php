<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Access;

use Closure;
use CoreX\Access\Contracts\AccessChecker;
use CoreX\Access\Enums\Scope;
use CoreX\Context\Contracts\CurrentWorkScope;
use CoreX\Context\Contracts\DataScopeFactory;
use CoreX\Context\Contracts\Principal;
use CoreX\Context\Contracts\TenantContextResolver;
use CoreX\Context\Contracts\WorkScopeRunner;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Context\SiteDataContext;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\SitesModule;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Single authoritative service owning transactional site/user/role locking
 * and CoreX Access permission verification across FlexCMS packages.
 */
final class SiteAccessGuard
{
    /**
     * Locks site, member, role assignments, role matrix, and direct grants in
     * canonical deadlock-free order inside an active transaction.
     */
    public function lockForWrite(
        SiteScope $scope,
        string $subjectId,
        string $entityKey = SitesModule::NODE,
        bool $lockSiteExclusive = false,
        ?int $expectedMemberVersion = null,
        bool $requireActiveMember = false,
        bool $sortDeterministically = false,
    ): ?object {
        $key = $scope->key()->columns();

        $siteQuery = DB::table('sit_sites')->where($key);
        $lockSiteExclusive ? $siteQuery->lockForUpdate()->first() : $siteQuery->sharedLock()->first();

        $memberQuery = DB::table('sit_users')->where($key)->where('subject_id', $subjectId);
        if ($requireActiveMember) {
            $memberQuery->whereNull('revoked_at');
            if ($expectedMemberVersion !== null) {
                $memberQuery->where('version', $expectedMemberVersion);
            }
        }
        $member = $memberQuery->sharedLock()->first(['subject_id', 'version']);

        if ($requireActiveMember && $member === null) {
            return null;
        }

        $subject = ['principal_type' => 'user', 'principal_id' => $subjectId];
        $roleQuery = DB::table('aut_role_assignments')->where($subject);
        if ($sortDeterministically) {
            $roleQuery->orderBy('role_id');
        }
        $roleIds = $roleQuery->sharedLock()->pluck('role_id')->all();

        $matrixQuery = DB::table('aut_role_matrix')
            ->whereIn('role_id', $roleIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $roleIds)
            ->where('entity_key', $entityKey);
        if ($sortDeterministically) {
            $matrixQuery->orderBy('role_id')->orderBy('action');
        }
        $matrixQuery->sharedLock()->get(['action', 'scope']);

        $directQuery = DB::table('aut_direct_grants')->where($subject);
        if ($sortDeterministically) {
            $directQuery->orderBy('permission_key');
        }
        $directQuery->sharedLock()->get(['permission_key']);

        return $member;
    }

    /**
     * Locks site, active member, role assignments, matrix rows for a specific action,
     * and direct grants (used by Extensions writes).
     */
    public function lockForAction(
        SiteScope $scope,
        string $subjectId,
        int $expectedMemberVersion,
        string $right,
    ): ?object {
        $key = $scope->key()->columns();
        DB::table('sit_sites')->where($key)->sharedLock()->first();
        $member = DB::table('sit_users')
            ->where($key)
            ->where('subject_id', $subjectId)
            ->where('version', $expectedMemberVersion)
            ->whereNull('revoked_at')
            ->sharedLock()
            ->first(['subject_id', 'version']);

        if ($member === null) {
            return null;
        }

        $user = ['principal_type' => 'user', 'principal_id' => $subjectId];
        $roles = DB::table('aut_role_assignments')->where($user)->orderBy('role_id')->sharedLock()->pluck('role_id');
        DB::table('aut_role_matrix')->whereIn('role_id', $roles)->where('action', $right)->sharedLock()->get();
        DB::table('aut_direct_grants')->where($user)->sharedLock()->get();

        return $member;
    }

    /**
     * Acquires shared locks in canonical C2/T10 order and returns the deterministic
     * permission snapshot used for publication version digests.
     *
     * @return array{memberVersion: int, roles: list<string>, matrix: list<array{role_id: string, action: string, scope: string}>, direct: list<string>}|null
     */
    public function lockAndSnapshot(
        SiteScope $scope,
        string $subjectId,
        int $expectedMemberVersion,
        string $entityKey = SitesModule::NODE,
    ): ?array {
        $keyCols = $scope->key()->columns();
        DB::table('sit_sites')->where($keyCols)->sharedLock()->first();

        $member = DB::table('sit_users')
            ->where($keyCols)
            ->where('subject_id', $subjectId)
            ->where('version', $expectedMemberVersion)
            ->whereNull('revoked_at')
            ->sharedLock()
            ->first(['subject_id', 'version']);

        if ($member === null) {
            return null;
        }

        return $this->collectPermissionSnapshot($member, $subjectId, $entityKey, lock: true);
    }

    /**
     * Non-locking permission snapshot for compare/prepare steps.
     *
     * @return array{memberVersion: int, roles: list<string>, matrix: list<array{role_id: string, action: string, scope: string}>, direct: list<string>}|null
     */
    public function snapshotPermissions(
        SiteScope $scope,
        string $subjectId,
        int $expectedMemberVersion,
        string $entityKey = SitesModule::NODE,
    ): ?array {
        $member = DB::table('sit_users')
            ->where($scope->key()->columns())
            ->where('subject_id', $subjectId)
            ->whereNull('revoked_at')
            ->first(['subject_id', 'version']);

        if ($member === null || ! is_int($member->version ?? null) || $member->version !== $expectedMemberVersion) {
            return null;
        }

        return $this->collectPermissionSnapshot($member, $subjectId, $entityKey, lock: false);
    }

    /**
     * @return array{memberVersion: int, roles: list<string>, matrix: list<array{role_id: string, action: string, scope: string}>, direct: list<string>}
     */
    private function collectPermissionSnapshot(\stdClass $member, string $subjectId, string $entityKey, bool $lock): array
    {
        $subject = ['principal_type' => 'user', 'principal_id' => $subjectId];

        $roleQuery = DB::table('aut_role_assignments')->where($subject)->orderBy('role_id');
        if ($lock) {
            $roleQuery->sharedLock();
        }
        $roleIds = array_values(array_map(strval(...), $roleQuery->pluck('role_id')->all()));

        $matrixQuery = DB::table('aut_role_matrix')
            ->whereIn('role_id', $roleIds === [] ? ['00000000-0000-0000-0000-000000000000'] : $roleIds)
            ->where('entity_key', $entityKey)
            ->orderBy('role_id')
            ->orderBy('action');
        if ($lock) {
            $matrixQuery->sharedLock();
        }
        /** @var list<array{role_id: string, action: string, scope: string}> $matrix */
        $matrix = array_values($matrixQuery
            ->get(['role_id', 'action', 'scope'])
            ->map(static fn (\stdClass $r): array => [
                'role_id' => is_string($r->role_id) ? $r->role_id : '',
                'action' => is_string($r->action) ? $r->action : '',
                'scope' => is_string($r->scope) ? $r->scope : '',
            ])
            ->all());

        $directQuery = DB::table('aut_direct_grants')->where($subject)->orderBy('permission_key');
        if ($lock) {
            $directQuery->sharedLock();
        }
        $direct = array_values(array_map(strval(...), $directQuery->pluck('permission_key')->all()));

        return [
            'memberVersion' => is_int($member->version ?? null) ? $member->version : 0,
            'roles' => $roleIds,
            'matrix' => $matrix,
            'direct' => $direct,
        ];
    }

    public function hasDirectGrant(string $subjectId, string $right, string $entityKey = SitesModule::NODE): bool
    {
        $now = now()->format('Y-m-d H:i:s.uP');
        $suffix = '.'.$entityKey.'.'.$right;

        $keys = DB::table('aut_direct_grants')
            ->where('principal_type', 'user')
            ->where('principal_id', $subjectId)
            ->where(static function (Builder $q) use ($now): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->pluck('permission_key')
            ->all();

        foreach ($keys as $key) {
            if (is_string($key) && (str_ends_with($key, $suffix) || $key === $entityKey.'.'.$right)) {
                return true;
            }
        }

        return false;
    }

    public function resolveRawMatrixScope(string $subjectId, string $right, string $entityKey = SitesModule::NODE): Scope
    {
        $now = now()->format('Y-m-d H:i:s.uP');
        $roleIds = DB::table('aut_role_assignments')
            ->whereIn('role_id', DB::table('aut_roles')->select('id')->whereNull('deleted_at'))
            ->where('principal_type', 'user')
            ->where('principal_id', $subjectId)
            ->where(static function (Builder $q) use ($now): void {
                $q->whereNull('expires_at')->orWhere('expires_at', '>', $now);
            })
            ->pluck('role_id')
            ->all();

        if ($roleIds === []) {
            return Scope::None;
        }

        $scopes = DB::table('aut_role_matrix')
            ->whereIn('role_id', $roleIds)
            ->where('entity_key', $entityKey)
            ->where('action', $right)
            ->whereNull('context_type')
            ->pluck('scope')
            ->all();

        $winner = Scope::None;
        foreach ($scopes as $raw) {
            if (! is_string($raw)) {
                continue;
            }
            $candidate = Scope::from($raw);
            if ($candidate->weight() > $winner->weight()) {
                $winner = $candidate;
            }
        }

        return $winner;
    }

    public function assertCurrentWorkScope(?ConnectionInterface $connection = null): void
    {
        if (app()->bound(DataScopeFactory::class) && app()->bound(CurrentWorkScope::class)) {
            $data = app(DataScopeFactory::class)->forCurrentPrincipal(app(TenantContextResolver::class)->current());
            app(CurrentWorkScope::class)->assert($data, $connection ?? DB::connection());
        }
    }

    public function allowed(Principal $principal, string $right, string $entityKey = SitesModule::NODE): bool
    {
        return app(AccessChecker::class)->allowed($principal, $entityKey, $right);
    }

    /**
     * Runs a write closure under the active SiteDataContext inside a CoreX WorkScopeRunner.
     *
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public function runInWriteTransaction(Closure $work, ?ConnectionInterface $connection = null): mixed
    {
        $db = $connection ?? DB::connection();
        $data = $this->activeDataScope();

        return $db->transaction(static fn (): mixed => $data instanceof DataScope
            ? app(WorkScopeRunner::class)->run($data, $work)
            : $work());
    }

    public function activeDataScope(): ?DataScope
    {
        if (app()->bound(SiteDataContext::class)) {
            $ctx = app(SiteDataContext::class);
            if ($ctx->has()) {
                return $ctx->current();
            }
        }

        return null;
    }

    public function requireActiveDataScope(): DataScope
    {
        return $this->activeDataScope() ?? throw new Denied('scope');
    }
}
