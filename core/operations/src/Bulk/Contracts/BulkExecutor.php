<?php

declare(strict_types=1);

namespace Flex\Operations\Bulk\Contracts;

use Flex\Operations\Bulk\Data\BulkContext;
use Flex\Operations\Bulk\Data\BulkStep;
use Flex\Operations\Bulk\Data\BulkStepResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface BulkExecutor
{
    public function step(BulkContext $context, BulkStep $step): BulkStepResult;
}
