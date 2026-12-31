<?php

declare(strict_types=1);

namespace Flex\Foundation\Foundation\Internal;

use Flex\Foundation\Context\Contracts\CurrentWorkScope;
use Flex\Foundation\Context\Contracts\DataScopeFactory;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\ScopePrincipal;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Foundation\Foundation\Data\LifecyclePlanRef;
use Flex\Foundation\Foundation\Data\ModuleRef;
use Flex\Foundation\Foundation\Data\PlanDigest;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Packman\Attributes\Internal;

#[Internal]
final readonly class LifecycleOperator
{
    public function __construct(private DataScopeFactory $scopes, private CurrentWorkScope $current, private TenantContextResolver $contexts, private Gate $gate) {}

    public function current(): DataScope
    {
        return $this->scopes->forCurrentPrincipal($this->contexts->current());
    }

    public function authorize(DataScope $scope, ModuleRef $target, string $ability, ?LifecyclePlanRef $ref = null, ?PlanDigest $digest = null): void
    {
        $this->current->assert($scope);
        $name = 'corex.lifecycle.'.$ability;

        if (($scope->workspaceId !== null && ! in_array($ability, ['enable', 'inspect'], true)) || ! $this->gate->has($name)) {
            throw new AuthorizationException('Current account lifecycle grant required.');
        }
        $this->gate->forUser(new ScopePrincipal(kind: $scope->principalKind, id: $scope->principalId))->authorize($name, [$scope, $target, $ref, $digest]);
    }
}
