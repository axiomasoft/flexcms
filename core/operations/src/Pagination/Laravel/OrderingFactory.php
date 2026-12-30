<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Pagination\Laravel;

use FlexCMS\Operations\Definition\Data\Operation;
use FlexCMS\Operations\Pagination\Contracts\OrderingRegistry;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OrderingFactory
{
    /** @param list<Operation> $operations */
    public static function fromOperations(array $operations): OrderingRegistry
    {
        return \FlexCMS\Operations\Pagination\Internal\OrderingRegistry::fromOperations($operations);
    }
}
