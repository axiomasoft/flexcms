<?php

declare(strict_types=1);

namespace FlexCMS\Publication\Contracts;

use FlexCMS\Sites\SiteScope;

/**
 * Narrow port for verifying extension render eligibility on every render and cache hit (C5/C9).
 */
interface ExtensionGate
{
    /**
     * @return array{allowed: bool, reason: string, grantVersion: int, fallback: bool}
     */
    public function forRender(SiteScope $scope, string $package, int $grantVersion): array;
}
