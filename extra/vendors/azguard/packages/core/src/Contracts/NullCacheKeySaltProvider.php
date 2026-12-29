<?php

declare(strict_types=1);

namespace AzGuard\Contracts;

use AzGuard\Contracts\Authorization\EvaluationContext;
use Packman\Attributes\Api;

/**
 * Default no-op salt provider contributing no additional cache key dimensions.
 */
#[Api(since: '1.0')]
final readonly class NullCacheKeySaltProvider implements CacheKeySaltProvider
{
    /**
     * @return array<string, string>
     */
    public function saltDimensions(EvaluationContext $context): array
    {
        return [];
    }
}
