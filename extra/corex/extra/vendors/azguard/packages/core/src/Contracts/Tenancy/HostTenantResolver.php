<?php

declare(strict_types=1);

namespace AzGuard\Contracts\Tenancy;

use AzGuard\Kernel\Identity\TenantRef;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** The live host partition constrains even explicit selections. Throw when unavailable. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface HostTenantResolver extends TenantResolver
{
    public function current(): TenantRef;
}
