<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Bus;

interface OperationRouteResolver
{
    /**
     * Resolves an operationId to `'local'`, `'wire:<appSlug>'`, or `null` when unavailable.
     */
    public function resolve(string $operationId): ?string;

    /**
     * Whether an operationId is compiled with #[AllowInTransaction] (local-only across all profiles).
     */
    public function isAllowedInTransaction(string $operationId): bool;
}
