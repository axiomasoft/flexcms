<?php

declare(strict_types=1);

namespace AzGuard\Authorization\Internal;

use AzGuard\Authorization\Internal\Cache\PermissionSetCache;
use AzGuard\Catalog\Internal\PanelCatalog;
use AzGuard\Catalog\Internal\RoleCompiler;
use AzGuard\Contracts\Sources\EvaluatesAutomaticRoles;
use AzGuard\Contracts\Sources\Source;
use AzGuard\Kernel\Decision\Grant;
use AzGuard\Kernel\Decision\RoleContribution;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use DateTimeImmutable;
use Illuminate\Support\Facades\Log;
use Packman\Attributes\Internal;
use Throwable;

/** @phpstan-import-type CompiledRole from RoleCompiler */
#[Internal]
final class ContributionQualifier
{
    /** @return array{CompiledRole|null, ?string} */
    public static function qualify(Source $source, Grant|RoleContribution $item, PanelCatalog $catalog, Panel $panel, TenantRef $tenant, DateTimeImmutable $now, ?PermissionSetCache $memo = null): array
    {
        if (! $item->activeAt($now)) {
            return [null, 'expired'];
        }

        $role = $item->role === null ? null : ($catalog->roles()[$item->role->key()] ?? null);
        $lookup = $role === null ? null : ($catalog->roleIndex()[$role['key']] ?? null);
        $automatic = $item instanceof RoleContribution && $source instanceof EvaluatesAutomaticRoles && $lookup !== null
            && $lookup['is_automatic'];

        if ($item->role !== null && ($role === null || (! $role['grantable'] && ! $automatic))) {
            $current = null;
            foreach ($catalog->roles() as $candidate) {
                if (in_array($item->role->key(), $candidate['former_keys'], true)) {
                    $current = $candidate['key'];

                    break;
                }
            }
            $reason = $current !== null ? 'former_role_key' : ($role === null ? 'unknown_role' : 'not_grantable_role');

            if ($memo === null || $memo->shouldLogIgnoredRole($panel->id(), $source::class, $reason, $item->role->full())) {
                try {
                    Log::notice('AzGuard ignored role contribution.', ['component' => $source::class, 'reason' => $reason, 'role' => $item->role->full(), 'current_key' => $current ?? $role['key'] ?? null]);
                } catch (Throwable) {
                }
            }

            return [null, $reason];
        }

        if (! $item->scope->tenant->equals($tenant)
            && ($role === null || ! in_array($role['class'], $panel->tenants()->globalRoles(), true))) {
            return [$role, 'global_role_not_allowed'];
        }

        if ($role !== null && ($item->scope->context->isGlobal() ? $role['scope_required'] : ! isset($lookup['scope_types'][$item->scope->context->type() ?? '']))) {
            return [$role, 'role_scope_not_accepted'];
        }

        return [$role, null];
    }
}
