<?php

declare(strict_types=1);

namespace Flex\Operations\Pagination\Laravel;

use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Pagination\Contracts\OrderingRegistry;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OrderingFactory
{
    /** @param list<Operation> $operations */
    public static function fromOperations(array $operations): OrderingRegistry
    {
        return \Flex\Operations\Pagination\Internal\OrderingRegistry::fromOperations($operations);
    }
}
