<?php

declare(strict_types=1);

namespace Flex\Operations\Bulk\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Operations\Bulk\Data\BulkOperationDefinition;
use Flex\Operations\Invocation\Data\OperationInvocation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface BulkDraftFactory
{
    public function create(OperationInvocation $invocation, DataScope $scope): BulkOperationDefinition;
}
