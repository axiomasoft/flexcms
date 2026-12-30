<?php

declare(strict_types=1);

namespace FlexCMS\Kernel\Entitlements;

/**
 * Product-neutral local entity quota cap limiter port.
 */
interface LocalEntityCapPort
{
    public function prepare(string $accountId, string $operation, string $metricKey, int $minimumEpoch = 1): PreparedEntityCap;
}
