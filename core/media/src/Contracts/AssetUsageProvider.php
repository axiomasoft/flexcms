<?php

declare(strict_types=1);

namespace CoreX\Media\Contracts;

use CoreX\Context\ExecutionContext;
use CoreX\Media\Data\AssetUsage;

interface AssetUsageProvider
{
    /** @return iterable<AssetUsage> */
    public function usagesOf(ExecutionContext $ctx, string $fileId): iterable;
}
