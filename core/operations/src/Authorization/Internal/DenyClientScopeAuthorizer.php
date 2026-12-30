<?php

declare(strict_types=1);

namespace FlexCMS\Operations\Authorization\Internal;

use FlexCMS\Foundation\Invocation\Contracts\RequestContext;
use FlexCMS\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use FlexCMS\Operations\Definition\Data\Operation;
use Override;
use Packman\Attributes\Internal;

/** @internal Allows legacy unscoped operations and fails closed once scopes are declared. */
#[Internal]
final class DenyClientScopeAuthorizer implements ClientScopeAuthorizer
{
    #[Override]
    public function allows(Operation $operation, RequestContext $context): bool
    {
        return $operation->requiredScopes === [];
    }
}
