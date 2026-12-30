<?php

declare(strict_types=1);

namespace FlexCMS\Dam\Contracts;

use FlexCMS\Dam\Data\AssetConversionRecord;
use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Resolves ready pre-generated conversions from `med_conversions` by `(fileId, version, specHash)`.
 */
interface AssetConversionResolver
{
    public function findReady(
        ExecutionContext $ctx,
        string $fileId,
        int $sourceVersion,
        string $specHash,
    ): ?AssetConversionRecord;
}
