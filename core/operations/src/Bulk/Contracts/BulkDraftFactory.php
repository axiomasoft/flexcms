<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bulk\Contracts;

use FlexCMS\Foundation\Data\Data\DataScope;
use FlexCMS\Operations\Bulk\Data\BulkOperationDefinition;
use FlexCMS\Operations\Invocation\Data\OperationInvocation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface BulkDraftFactory
{
    public function create(OperationInvocation $invocation, DataScope $scope): BulkOperationDefinition;
}
