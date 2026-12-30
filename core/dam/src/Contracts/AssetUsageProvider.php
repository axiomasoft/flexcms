<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Contracts;

use FlexCMS\Dam\Data\AssetUsage;
use FlexCMS\Foundation\Context\ExecutionContext;

interface AssetUsageProvider
{
    /** @return iterable<AssetUsage> */
    public function usagesOf(ExecutionContext $ctx, string $fileId): iterable;
}
