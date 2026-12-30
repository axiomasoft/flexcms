<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Authorization\Internal;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Operations\Authorization\Contracts\OperationAuthorizer;
use FlexCMS\Operations\Definition\Data\Operation;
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
