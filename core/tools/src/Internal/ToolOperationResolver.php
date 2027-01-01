<?php

declare(strict_types=1);

namespace Flex\Tools\Internal;

use Flex\Operations\Definition\Contracts\OperationRegistry;
use Flex\Operations\Definition\Data\Operation;
use Flex\Tools\Data\ToolDescriptor;
use Packman\Attributes\Internal;

/** Tools may reference only v2 operations declared by their own module. */
#[Internal]
final readonly class ToolOperationResolver
{
    public function __construct(private OperationRegistry $operations) {}

    public function resolve(ToolDescriptor $tool): ?Operation
    {
        $reference = $tool->operationRef;
        if ($reference === null || ! str_starts_with($reference, 'v2:')) {
            return null;
        }

        $operation = $this->operations->find('v2', substr($reference, 3));

        return $operation !== null && $operation->module === $tool->module ? $operation : null;
    }
}
