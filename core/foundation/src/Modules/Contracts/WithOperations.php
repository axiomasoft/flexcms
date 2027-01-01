<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Contracts;

/**
 * The module owns these handlers. Only explicit exposure attributes can add
 * an operation to the API or MCP catalogue.
 */
interface WithOperations
{
    /** @return list<class-string> */
    public function operations(): array;
}
