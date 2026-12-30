<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Entitlements;

/**
 * Product-neutral prepared local entity cap guard port.
 */
interface PreparedEntityCap
{
    public function assertAndIncrement(string $scopeId, string $metricKey, int $delta = 1): void;
}
