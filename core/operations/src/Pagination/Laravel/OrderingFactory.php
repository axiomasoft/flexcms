<?php

declare(strict_types=1);

namespace Flex\Operations\Pagination\Laravel;

use Flex\Operations\Definition\Data\Operation;
use Flex\Operations\Pagination\Contracts\OrderingRegistry;
use Flex\Operations\Pagination\Internal\OrderingRegistry as Registry;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

#[Spi(kind: SpiKind::Call, since: '1.0')]
final class OrderingFactory
{
    /** @param list<Operation> $operations */
    public static function fromOperations(array $operations): OrderingRegistry
    {
        return Registry::fromOperations($operations);
    }

    /**
     * Build a local ordering without publishing it in the operation catalogue.
     *
     * @param  array<string, 'string'|'int'|'float'|'bool'>  $fields  Field types in cursor order, ending with the unique key.
     */
    public static function forCursor(
        string $operationId,
        string $ordering,
        array $fields,
        string $unique,
        string $direction = 'asc',
    ): OrderingRegistry {
        return Registry::fromPagination($operationId, [
            'ordering' => $ordering,
            'direction' => $direction,
            'fields' => array_keys($fields),
            'types' => array_values($fields),
            'unique' => $unique,
        ]);
    }
}
