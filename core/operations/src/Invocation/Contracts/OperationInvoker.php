<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Invocation\Contracts;

use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use FlexCMS\Operations\Invocation\Data\OperationResult;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface OperationInvoker
{
    public function invoke(OperationInvocation $invocation): OperationResult;
}
