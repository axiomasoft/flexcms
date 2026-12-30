<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Metadata\Contracts;

use FlexCMS\Foundation\Invocation\Contracts\OperationHandler;
use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Operations\Metadata\Data\MetadataView;
use Packman\Attributes\Internal;

#[Internal]
interface MetadataOperation extends OperationHandler
{
    /** @param array<string, string> $parameters */
    public function describe(RequestContext $context, array $parameters): MetadataView;
}
