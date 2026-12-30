<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Cost\Contracts;

use FlexCMS\Operations\Cost\Data\CostInput;
use FlexCMS\Operations\Cost\Data\EstimatedCost;
use FlexCMS\Operations\Definition\Data\Operation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OperationCostEstimator
{
    public function estimate(Operation $operation, CostInput $input): EstimatedCost;
}
