<?php

declare(strict_types=1);

namespace AzGuard\Contracts\Tenancy;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * A resource model that declares the column holding its owning tenant key, enabling exact SQL visibility queries
 * on multi-tenant panels without assignment scopes.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface MapsTenant
{
    public function azguardTenantColumn(): string;
}
