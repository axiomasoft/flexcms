<?php

declare(strict_types=1);

namespace Flex\Tools\Contracts;

use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Tools\Data\ToolCatalogueView;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface ToolCatalogue
{
    public function discover(RequestContext $context): ToolCatalogueView;
}
