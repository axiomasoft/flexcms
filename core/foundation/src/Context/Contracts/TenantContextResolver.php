<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

use Flex\Foundation\Context\Data\TenantContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Resolves the active TenantContext from the ambient ExecutionContext.
 * Cloud implementations live in flexcms/tenancy; boxed installs default to
 * ExecutionContextTenantResolver.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface TenantContextResolver
{
    public function current(): TenantContext;
}
