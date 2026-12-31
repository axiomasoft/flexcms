<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Contracts;

use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Invocation\Data\AcceptedOperation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface OperationAcceptance
{
    /** @param array<array-key, mixed> $result */
    public function acceptance(RequestContext $context, array $result): ?AcceptedOperation;
}
