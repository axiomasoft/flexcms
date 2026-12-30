<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Cost\Internal;

use FlexCMS\Operations\Cost\Contracts\BudgetReservation;
use FlexCMS\Operations\Cost\Data\ActualCost;
use FlexCMS\Operations\Cost\Data\ThrottleStatus;
use Override;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final readonly class SqlBudgetReservation implements BudgetReservation
{
    public function __construct(
        private SqlOperationBudget $budget,
        private string $id,
        public ThrottleStatus $throttleStatus,
    ) {}

    #[Override]
    public function settle(ActualCost $cost): void
    {
        $this->budget->settle(id: $this->id, cost: $cost);
    }

    #[Override]
    public function reject(): void
    {
        $this->budget->reject($this->id);
    }
}
