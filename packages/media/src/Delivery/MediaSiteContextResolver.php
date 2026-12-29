<?php

declare(strict_types=1);

namespace FlexCMS\Media\Delivery;

use CoreX\Context\ExecutionContext;

interface MediaSiteContextResolver
{
    public function resolveByHandle(string $siteHandle): ?ExecutionContext;
}
