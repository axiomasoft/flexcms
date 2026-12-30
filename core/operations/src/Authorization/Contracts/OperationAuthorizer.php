<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Authorization\Contracts;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Operations\Definition\Data\Operation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OperationAuthorizer
{
    /** Capability check; handlers must additionally scope individual resource lookups. */
    public function allows(Operation $operation, RequestContext $context): bool;
}
