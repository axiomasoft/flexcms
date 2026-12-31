<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Contracts;

use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface DataScopeFactory
{
    public function forCurrentPrincipal(TenantContext $context): DataScope;
}
