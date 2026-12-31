<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Internal;

use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Authorization\Contracts\OperationAuthorizer;
use Flex\Operations\Definition\Data\Operation;
use Override;
use Packman\Attributes\Internal;

/** @internal */
#[Internal]
final class DenyOperationAuthorizer implements OperationAuthorizer
{
    #[Override]
    public function allows(Operation $operation, RequestContext $context): bool
    {
        return false;
    }
}
