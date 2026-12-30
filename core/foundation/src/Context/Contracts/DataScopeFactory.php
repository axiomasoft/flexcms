<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Contracts;

use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Data\Data\DataScope;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface DataScopeFactory
{
    public function forCurrentPrincipal(TenantContext $context): DataScope;
}
