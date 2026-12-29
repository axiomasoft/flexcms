<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

/**
 * Narrow port for verifying extension render eligibility on every render and cache hit.
 */
interface ExtensionGate
{
    /**
     * @return array{allowed: bool, reason: string, grantVersion: int, fallback: bool}
     */
    public function forRender(object $scope, string $package, int $grantVersion): array;
}
