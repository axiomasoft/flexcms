<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Contracts;

use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Definition\Data\Operation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OperationAuthorizer
{
    /** Capability check; handlers must additionally scope individual resource lookups. */
    public function allows(Operation $operation, RequestContext $context): bool;
}
