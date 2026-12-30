<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bulk\Contracts;

use FlexCMS\Operations\Bulk\Data\BulkContext;
use FlexCMS\Operations\Bulk\Data\BulkStep;
use FlexCMS\Operations\Bulk\Data\BulkStepResult;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface BulkExecutor
{
    public function step(BulkContext $context, BulkStep $step): BulkStepResult;
}
