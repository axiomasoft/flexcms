<?php

declare(strict_types=1);

namespace Flex\Media\Delivery;

use Flex\Foundation\Context\ExecutionContext;

interface MediaSiteContextResolver
{
    public function resolveByHandle(string $siteHandle): ?ExecutionContext;
}
