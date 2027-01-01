<?php

declare(strict_types=1);

namespace Flex\Extensions;

use Flex\Access\Contracts\AccessChecker;
use Flex\Extensions\Enums\ExtensionAbility;
use Flex\Extensions\Exceptions\ExtensionException;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\ExecutionContext;

final readonly class Access
{
    public function __construct(private AccessChecker $checker) {}

    public function allowed(ExecutionContext $scope, Principal $actor, ExtensionAbility $ability): bool
    {
        return $scope->installationId !== ''
            && $scope->scope->scopeType === 'site'
            && $scope->scope->scopeId !== ''
            && $this->checker->allowed($actor, ExtensionsModule::ENTITY_KEY, $ability->value);
    }

    /** The caller must pass the actual requester. A missing worker identity must never use an ambient login. */
    public function check(ExecutionContext $scope, ?Principal $actor, ExtensionAbility $ability): string
    {
        if (! $actor instanceof Principal || ! $this->allowed($scope, $actor, $ability)) {
            throw new ExtensionException('forbidden', 403);
        }

        return $actor->principalId();
    }
}
