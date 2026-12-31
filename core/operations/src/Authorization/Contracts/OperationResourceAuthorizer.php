<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Contracts;

use Flex\Operations\Idempotency\Data\StoredOperationOutcome;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface OperationResourceAuthorizer
{
    public function authorize(OperationInvocation $invocation, ?StoredOperationOutcome $outcome = null): void;
}
