<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Cost\Contracts;

use FlexCMS\Operations\Cost\Data\BudgetScope;
use FlexCMS\Operations\Cost\Data\EstimatedCost;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface OperationBudget
{
    public function reserve(BudgetScope $scope, EstimatedCost $cost): BudgetReservation;
}
