<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Ports;

use FlexCMS\Kernel\Scope\ScopeContext;

/**
 * Pure audit logging port decoupling domain handlers from underlying storage adapters.
 */
interface AuditPort
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function record(
        string $action,
        string $resourceType,
        string $resourceId,
        array $attributes = [],
        ?ScopeContext $scope = null,
    ): string;
}
