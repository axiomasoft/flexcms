<?php

declare(strict_types=1);

namespace FlexStore\CmsBridge\Adapters;

use FlexCMS\Foundation\Context\ExecutionContext;
use FlexCMS\Publication\Contracts\ReleaseRepository;
use FlexStore\Core\Contracts\PathAvailabilityChecker;

final class CmsPathAvailabilityChecker implements PathAvailabilityChecker
{
    public function isAvailable(ExecutionContext $context, string $slug): bool
    {
        if (! app()->bound(ReleaseRepository::class)) {
            return true;
        }

        $path = '/'.ltrim($slug, '/');

        return app(ReleaseRepository::class)->resolveRoute($context, $context->locale, $path) === null;
    }
}
