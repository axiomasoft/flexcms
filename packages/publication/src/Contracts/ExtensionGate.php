<?php

declare(strict_types=1);

namespace Flex\Publication\Contracts;

use Flex\Foundation\Context\ExecutionContext;

/**
 * Narrow port for verifying extension render eligibility on every render and cache hit.
 */
interface ExtensionGate
{
    /**
     * @return array{allowed: bool, reason: string, grantVersion: int, fallback: bool}
     */
    public function forRender(ExecutionContext $scope, string $package, int $grantVersion): array;
}
