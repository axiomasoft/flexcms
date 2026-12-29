<?php

declare(strict_types=1);

namespace AzGuard\Changes;

use AzGuard\Authorization\Internal\Authorizer;
use AzGuard\Contracts\Changes\ChangePipe;
use AzGuard\Directories\Internal\DirectoryResolver;
use AzGuard\Kernel\Decision\PermissionAuthority;
use AzGuard\Kernel\Identity\ActorRef;
use AzGuard\Kernel\Identity\PermissionKey;
use AzGuard\Kernel\Identity\SubjectRef;
use AzGuard\Kernel\Internal\PatternMatcher;
use AzGuard\Panels\Internal\PanelRegistry;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tenancy\TenantMode;
use Closure;
use Packman\Attributes\Api;

/**
 * Opt-in change pipe that prevents privilege escalation by non-super-admin acting users.
 *
 * When attached via `changing([PreventPrivilegeEscalation::class])`, system and console operations
 * and super-admin actors proceed unchanged. Any other acting user is blocked from granting a
 * super-admin role or granting a role or permission that confers permissions the acting user does
 * not themselves hold in that panel and scope.
 */
#[Api(since: '1.0')]
final readonly class PreventPrivilegeEscalation implements ChangePipe
{
    public function handle(Change $change, Closure $next): ChangeResult
    {
        if (! $change->type->isGrant()) {
            return $next($change);
        }

        $context = $change->context();
        $actor = $context->actor;

        if ($actor === null || $actor->type === ActorRef::SYSTEM_TYPE || $actor->id === null) {
            return $next($change);
        }

        $panel = $context->panel;
        $scope = $context->scope;
        $actorSubject = SubjectRef::of($actor->type, $actor->id);

        if (! $panel->accepts($actorSubject)) {
            $change->cancel('Acting user is not an accepted subject of panel "'.$panel->id().'".');
        }

        $container = $panel->sourceContainer();

        if ($panel->tenants()->mode() === TenantMode::Required && ! $scope->tenant->isGlobal()) {
            $membership = DirectoryResolver::resolveTenantMembership($panel, $container);

            if ($membership !== null && ! $membership->isMember($actorSubject, $scope->tenant)) {
                $change->cancel('Acting user is not a member of tenant "'.$scope->tenant->key().'".');
            }
        }

        $authorizer = $container->make(Authorizer::class);

        if ($authorizer->isSuperAdmin($panel, $actorSubject, $scope, $context->actorModel, true)) {
            return $next($change);
        }

        $registry = $container->make(PanelRegistry::class);
        $writer = $panel->writerSource();
        $catalog = $writer instanceof DatabaseSource
            ? $writer->lockedReads($panel)->catalog($scope->tenant)
            : $registry->catalog($panel->id());

        $patterns = [];

        if ($change->type === ChangeType::GrantRole && $change->role !== null) {
            $compiledRole = $catalog->roles()[$change->role->key()] ?? null;

            if ($context->role?->superAdmin() === true || ($compiledRole !== null && $compiledRole['super_admin'])) {
                $change->cancel('Non-super-admin actors cannot grant super-admin role "'.$change->role->key().'".');
            }

            if ($compiledRole === null) {
                $change->cancel('Cannot verify permissions of unknown role "'.$change->role->key().'".');
            }

            $patterns = $compiledRole['permissions'];
        } elseif ($change->type === ChangeType::GrantPermission && $change->permission !== null) {
            $patterns = [$change->permission->local()];
        }

        if ($patterns === []) {
            return $next($change);
        }

        $actorPermissions = $authorizer->permissionSet($panel, $actorSubject, $scope, $context->actorModel, true);

        foreach ($patterns as $pattern) {
            if (! str_ends_with($pattern, '*')) {
                if (! $actorPermissions->covers(PermissionKey::of($panel->id(), $pattern))) {
                    $change->cancel('Acting user does not hold permission "'.$pattern.'" in panel "'.$panel->id().'".');
                }

                continue;
            }

            if ($change->type === ChangeType::GrantPermission && $catalog->isDynamic()) {
                $change->cancel('Non-super-admin actors cannot grant wildcard permission "'.$pattern.'" in dynamic panel "'.$panel->id().'".');
            }

            $matched = false;

            foreach ($catalog->all() as $local => $definition) {
                if ($definition->authority !== PermissionAuthority::Grants) {
                    continue;
                }

                if (! PatternMatcher::coversValidated($pattern, $local)) {
                    continue;
                }

                $matched = true;

                if (! $actorPermissions->covers(PermissionKey::of($panel->id(), $local))) {
                    $change->cancel('Acting user does not hold permission "'.$local.'" covered by "'.$pattern.'" in panel "'.$panel->id().'".');
                }
            }

            if (! $matched) {
                $change->cancel('Acting user cannot grant wildcard pattern "'.$pattern.'" with no matching permissions in panel "'.$panel->id().'".');
            }
        }

        return $next($change);
    }
}
