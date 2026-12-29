<?php

declare(strict_types=1);

namespace AzGuard\Context\Internal;

use AzGuard\Contracts\Tenancy\HostTenantResolver;
use AzGuard\Exceptions\Changes\TenantMismatchException;
use AzGuard\Exceptions\Changes\TenantRequiredException;
use AzGuard\Kernel\Identity\TenantRef;
use AzGuard\Panels\Panel;
use AzGuard\Tenancy\TenantMode;
use Packman\Attributes\Internal;

/** @internal The tenant of an access: the one given, the current context, or the global tenant of a panel without tenants. */
#[Internal]
final class RequiredTenant
{
    private function __construct() {}

    /** A host partition is authoritative regardless of request resolver order. */
    public static function host(Panel $panel, ?TenantRef $explicit, ?TenantRef $ambient): ?TenantRef
    {
        if ($panel->tenants()->mode() === TenantMode::None) {
            return null;
        }

        $tenant = null;
        foreach ($panel->tenantResolvers() as $declared) {
            if (! is_a($declared, HostTenantResolver::class, true)) {
                continue;
            }

            $resolver = is_string($declared) ? $panel->sourceContainer()->make($declared) : $declared;

            if (! $resolver instanceof HostTenantResolver) {
                throw new TenantMismatchException('Invalid host tenant resolver binding.');
            }

            $current = $resolver->current();

            if ($tenant !== null && ! $tenant->equals($current)) {
                throw new TenantMismatchException('Host tenant resolvers disagree.');
            }

            if (($explicit !== null && ! $current->equals($explicit)) || ($ambient !== null && ! $current->equals($ambient))) {
                throw new TenantMismatchException('Panel access leaves the active host tenant.');
            }
            $tenant = $current;
        }

        return $tenant;
    }

    /** @throws TenantRequiredException|TenantMismatchException */
    public static function of(Panel $panel, ?TenantRef $explicit): TenantRef
    {
        $ambient = $panel->sourceContainer()->make(CurrentContext::class)->get($panel)?->tenant;
        $host = self::host($panel, $explicit, $ambient);

        if ($host !== null) {
            if ($host->isGlobal()) {
                throw new TenantRequiredException('The host has no active tenant for panel '.$panel->id().'.');
            }

            if ($host->type() !== $panel->tenants()->definition()?->type()) {
                throw new TenantMismatchException('Panel access leaves the active host tenant.');
            }

            return $host;
        }

        $tenant = $explicit ?? $ambient;

        if ($tenant !== null) {
            return $tenant;
        }

        if ($panel->tenants()->mode() === TenantMode::None) {
            return TenantRef::global();
        }

        throw new TenantRequiredException('Panel '.$panel->id().' has tenants: choose one with inTenant(); nothing is read or changed across tenants.');
    }
}
