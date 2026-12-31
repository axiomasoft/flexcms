<?php

declare(strict_types=1);

namespace Flex\Operations\Cost\Contracts;

use Flex\Operations\Cost\Data\BudgetScope;
use Flex\Operations\Cost\Data\EstimatedCost;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OperationBudget
{
    public function reserve(BudgetScope $scope, EstimatedCost $cost): BudgetReservation;
}
