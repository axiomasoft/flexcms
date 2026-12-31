<?php

declare(strict_types=1);

namespace Flex\Operations\Cost\Contracts;

use Flex\Operations\Cost\Data\BudgetReceipt;
use Flex\Operations\Cost\Data\BudgetScope;
use Flex\Operations\Cost\Data\EstimatedCost;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '2.0.0')]
interface DurableOperationBudget extends OperationBudget
{
    public function reserveAttempt(BudgetScope $scope, EstimatedCost $cost, string $reservationId): BudgetReservation;

    public function recover(BudgetReceipt $receipt): void;
}
