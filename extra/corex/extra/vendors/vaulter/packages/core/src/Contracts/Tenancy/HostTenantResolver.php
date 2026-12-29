<?php

declare(strict_types=1);

namespace Vaulter\Contracts\Tenancy;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * The host restores the execution frame before Vaulter runs. Workers verify job keys against
 * this live resolver and cannot replace it to switch tenants. Null means explicit central work.
 */
#[Spi(SpiKind::Implement)]
interface HostTenantResolver extends TenantResolver
{
    /** Return the exact local key, or throw when the host frame is unavailable. */
    public function current(): ?string;
}
