<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Contracts;

use Flex\Operations\Idempotency\Data\StoredOperationOutcome;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/** Side-effect-free current-authority projection applied to fresh and replayed outcomes. */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface ReplayAuthorizer
{
    public function authorize(
        OperationInvocation $invocation,
        StoredOperationOutcome $outcome,
        bool $replayed,
    ): StoredOperationOutcome;
}
