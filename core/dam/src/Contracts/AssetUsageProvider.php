<?php

declare(strict_types=1);

namespace Flex\Dam\Contracts;

use Flex\Dam\Data\AssetUsage;
use Flex\Foundation\Context\ExecutionContext;

interface AssetUsageProvider
{
    /** @return iterable<AssetUsage> */
    public function usagesOf(ExecutionContext $ctx, string $fileId): iterable;
}
