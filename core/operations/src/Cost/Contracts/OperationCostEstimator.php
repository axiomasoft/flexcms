<?php

declare(strict_types=1);

namespace Flex\Operations\Cost\Contracts;

use Flex\Operations\Cost\Data\CostInput;
use Flex\Operations\Cost\Data\EstimatedCost;
use Flex\Operations\Definition\Data\Operation;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OperationCostEstimator
{
    public function estimate(Operation $operation, CostInput $input): EstimatedCost;
}
