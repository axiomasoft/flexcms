<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Authorization\Contracts;

use FlexCMS\Operations\Idempotency\Data\StoredOperationOutcome;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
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
