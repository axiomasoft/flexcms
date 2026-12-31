<?php

declare(strict_types=1);

namespace Flex\Operations\Invocation\Contracts;

use Flex\Operations\Cost\Data\BudgetAttempt;
use Flex\Operations\Cost\Data\BudgetInvocationResult;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '2.0.0')]
interface TransactionalOperationInvoker
{
    public function invokeTransactional(OperationInvocation $invocation, BudgetAttempt $attempt): BudgetInvocationResult;
}
