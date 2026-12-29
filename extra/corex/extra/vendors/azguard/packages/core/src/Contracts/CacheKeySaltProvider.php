<?php

declare(strict_types=1);

namespace AzGuard\Contracts;

use AzGuard\Contracts\Authorization\EvaluationContext;
use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;

/**
 * Host-supplied salt dimensions folded into permission-set cache keys.
 */
#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CacheKeySaltProvider
{
    /**
     * @return array<string, string>
     */
    public function saltDimensions(EvaluationContext $context): array;
}
