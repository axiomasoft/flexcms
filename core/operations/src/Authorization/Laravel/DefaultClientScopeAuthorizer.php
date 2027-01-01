<?php

declare(strict_types=1);

namespace Flex\Operations\Authorization\Laravel;

use Flex\Access\Principal as AccessPrincipal;
use Flex\Foundation\Invocation\Contracts\RequestContext;
use Flex\Operations\Authorization\Contracts\ClientScopeAuthorizer;
use Flex\Operations\Definition\Data\Operation;
use Override;

final class DefaultClientScopeAuthorizer implements ClientScopeAuthorizer
{
    #[Override]
    public function allows(Operation $operation, RequestContext $context): bool
    {
        if ($operation->requiredScopes === []) {
            return true;
        }

        $principal = $context->principal();
        if (! $principal instanceof AccessPrincipal) {
            return false;
        }

        foreach ($operation->requiredScopes as $scope) {
            if (! $principal->hasAbility($scope)) {
                return false;
            }
        }

        return true;
    }
}
