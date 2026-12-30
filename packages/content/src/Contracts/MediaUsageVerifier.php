<?php

declare(strict_types=1);

namespace FlexCMS\Content\Contracts;

use FlexCMS\Foundation\Context\ExecutionContext;

/**
 * Verifies that a media file UUID has approved usage for the exact ExecutionContext.
 */
interface MediaUsageVerifier
{
    public function isApproved(ExecutionContext $ctx, string $fileId): bool;
}
