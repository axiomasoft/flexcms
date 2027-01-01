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
use AzGuard\Panels\Panel;
use AzGuard\Sources\Database\DatabaseSource;
use AzGuard\Tenancy\TenantMode;
use Closure;
use DateTimeImmutable;
use Packman\Attributes\Api;

/**
 * Opt-in change pipe that prevents privilege escalation by non-super-admin acting users.
 *
 * When attached via `changing([PreventPrivilegeEscalation::class])`, system and console operations
 * and super-admin actors proceed unchanged. Any other acting user is blocked from granting a
 * super-admin role or granting a role or permission that confers permissions the acting user does
 * not themselves hold in that panel and scope. An update of a stored grant that extends its expiry or
 * changes its fields is checked like a new grant; one that only shortens it proceeds.
 */
#[Api(since: '1.0')]
final readonly class PreventPrivilegeEscalation implements ChangePipe
{
    public function handle(Change $change, Closure $next): ChangeResult
    {
        if (! $change->type->isGrant() && $change->type !== ChangeType::UpdateGrant) {
            return $next($change);
        }

        $context = $change->context();
        $actor = $context->actor;

        if ($actor === null) {
            if ($change->hasUnacceptedActor()) {
                $change->cancel('Authenticated user is not an accepted subject of panel "'.$context->panel->id().'".');
            }

            return $next($change);
        }

        if ($actor->type === ActorRef::SYSTEM_TYPE || $actor->id === null) {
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

        if ($change->type === ChangeType::UpdateGrant && self::onlyShortens($change, $context, $panel)) {
            return $next($change);
        }

        $patterns = [];

        if ($change->role !== null) {
            $compiledRole = $catalog->roles()[$change->role->key()] ?? null;

            if ($context->role?->superAdmin() === true || ($compiledRole !== null && $compiledRole['super_admin'])) {
                $change->cancel('Non-super-admin actors cannot grant super-admin role "'.$change->role->key().'".');
            }

            if ($compiledRole === null) {
                $change->cancel('Cannot verify permissions of unknown role "'.$change->role->key().'".');
            }

            $patterns = $compiledRole['permissions'];
        } elseif ($change->permission !== null) {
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

            if ($catalog->isDynamic()) {
                $target = $change->role !== null ? 'role "'.$change->role->key().'" with wildcard pattern' : 'wildcard permission';
                $change->cancel('Non-super-admin actors cannot grant '.$target.' "'.$pattern.'" in dynamic panel "'.$panel->id().'".');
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

    /** Whether an update leaves the fields of the stored grant as they are and its expiry no later. */
    private static function onlyShortens(Change $change, ChangeContext $context, Panel $panel): bool
    {
        $writer = $panel->writerSource();
        $until = $context->proposed['until'] ?? null;
        $fields = $context->proposed['fields'] ?? [];

        if (! $writer instanceof DatabaseSource || $change->grantId === null || ! is_array($fields)) {
            return false;
        }
        $reads = $writer->lockedReads($panel);
        $stored = $reads->find($change->grantId, $context->scope->tenant, $change->origin);

        if ($stored === null || ($stored->until !== null && (! $until instanceof DateTimeImmutable || $until > $stored->until))) {
            return false;
        }
        $schema = $reads->fields($change->isRole() ? 'role' : 'permission');

        return $schema->canonical($schema->toRow($fields)) === $stored->fields;
    }
}
