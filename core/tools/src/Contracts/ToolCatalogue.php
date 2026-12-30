<?php

declare(strict_types=1);

namespace FlexCMS\Tools\Contracts;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Tools\Data\ToolCatalogueView;
use Packman\Attributes\Api;

#[Api(since: '1.0')]
interface ToolCatalogue
{
    public function discover(RequestContext $context): ToolCatalogueView;
}
