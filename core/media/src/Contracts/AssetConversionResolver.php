<?php

declare(strict_types=1);

namespace CoreX\Media\Contracts;

use CoreX\Context\ExecutionContext;
use CoreX\Media\Data\AssetConversionRecord;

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
