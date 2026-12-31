<?php

declare(strict_types=1);

namespace Flex\Operations\Metadata\Contracts;

use Flex\Foundation\Invocation\Contracts\OperationHandler;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Metadata\Data\MetadataView;
use Packman\Attributes\Internal;

#[Internal]
interface MetadataOperation extends OperationHandler
{
    /** @param array<string, string> $parameters */
    public function describe(RequestContext $context, array $parameters): MetadataView;
}
