<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Internal;

use Closure;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\WorkPrincipalAuthority;
use Flex\Foundation\Context\Data\ScopePrincipal;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Data\Data\DataScope;
use Illuminate\Contracts\Auth\Factory;
use Packman\Attributes\Internal;

#[Internal]
final readonly class AuthenticatedWorkPrincipal implements WorkPrincipalAuthority
{
    public function __construct(private Factory $auth) {}

    public function current(TenantContext $context): ScopePrincipal
    {
        $user = $this->auth->guard()->user();

        if (! $user instanceof Principal) {
            throw new ScopeContextMismatch('An authenticated work principal is required.');
        }

        return new ScopePrincipal(kind: $user->principalType()->value, id: $user->principalId());
    }

    public function run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed
    {
        if ($durable) {
            throw new ScopeContextMismatch('The host must register authority to resume this principal from durable work.');
        }
        $principal = $this->current($context);

        if ($principal->kind !== $scope->principalKind || $principal->id !== $scope->principalId) {
            throw new ScopeContextMismatch('The work principal does not match the authenticated principal.');
        }

        return $work();
    }
}
