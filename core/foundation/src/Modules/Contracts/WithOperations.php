<?php

declare(strict_types=1);

namespace Flex\Foundation\Modules\Contracts;

/**
 * Declares platform operations and optional MCP exposure metadata.
 * Must return only scalars and class-strings (no Closures).
 */
interface WithOperations
{
    /**
     * @return list<array{operationId: string, handler: class-string, mcpExposure?: bool}>
     */
    public function operations(): array;
}
