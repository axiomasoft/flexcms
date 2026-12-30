<?php

declare(strict_types=1);

namespace FlexStore\Core\Support;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexStore\Core\Contracts\PathAvailabilityChecker;

/**
 * Standalone default: no CMS route collisions when cms-bridge is absent.
 */
final class AllowAllPathsChecker implements PathAvailabilityChecker
{
    public function isAvailable(ExecutionContext $context, string $slug): bool
    {
        return true;
    }
}
