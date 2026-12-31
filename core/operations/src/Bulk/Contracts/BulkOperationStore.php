<?php

declare(strict_types=1);

namespace Flex\Operations\Bulk\Contracts;

use Flex\Foundation\Data\Data\DataScope;
use Flex\Operations\Bulk\Data\BulkOperation;
use Flex\Operations\Bulk\Data\BulkOperationDefinition;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface BulkOperationStore
{
    public function submit(BulkOperationDefinition $definition): BulkOperation;

    public function find(DataScope $scope, string $id): ?BulkOperation;

    public function claim(DataScope $scope, string $worker): ?BulkOperation;

    public function ownsClaim(DataScope $scope, BulkOperation $operation): bool;

    public function save(BulkOperation $operation, string $leaseOwner, int $revision): bool;

    public function cancel(DataScope $scope, string $id): BulkOperation;
}
