<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Contracts;

use FlexCMS\Operations\Cost\Data\BudgetAttempt;
use FlexCMS\Operations\Cost\Data\BudgetInvocationResult;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface TransactionalOperationInvoker
{
    public function invokeTransactional(OperationInvocation $invocation, BudgetAttempt $attempt): BudgetInvocationResult;
}
