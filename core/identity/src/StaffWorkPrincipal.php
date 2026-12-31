<?php

declare(strict_types=1);

namespace Flex\Identity;

use Closure;
use Flex\Foundation\Context\Contracts\Principal;
use Flex\Foundation\Context\Contracts\WorkPrincipalAuthority;
use Flex\Foundation\Context\Data\ScopePrincipal;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Foundation\Context\Laravel\WorkAuthentication;
use Flex\Foundation\Data\Data\DataScope;
use Flex\Identity\Models\StaffUser;
use Illuminate\Auth\AuthManager;
use Illuminate\Contracts\Config\Repository as ConfigRepository;

final readonly class StaffWorkPrincipal implements WorkPrincipalAuthority
{
    public function __construct(
        private AuthManager $auth,
        private WorkAuthentication $frame,
        private ConfigRepository $config,
    ) {}

    public function current(TenantContext $context): ScopePrincipal
    {
        $user = $this->auth->guard(StaffUser::AUTH_GUARD)->user() ?? $this->auth->guard()->user();
        if (! $user instanceof Principal) {
            throw new ScopeContextMismatch('An authenticated work principal is required.');
        }
        if ($user instanceof StaffUser) {
            $this->assertActiveStaff($user);
        }

        return new ScopePrincipal(kind: $user->principalType()->value, id: $user->principalId());
    }

    public function run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed
    {
        if (! $durable) {
            $principal = $this->current($context);
            if ($principal->kind !== $scope->principalKind || $principal->id !== $scope->principalId) {
                throw new ScopeContextMismatch('The work principal does not match the authenticated principal.');
            }

            return $work();
        }

        if ($scope->principalKind !== 'user') {
            throw new ScopeContextMismatch('Only user principals can be resumed for durable work.');
        }

        $staff = StaffUser::query()->whereKey($scope->principalId)->first();
        if (! $staff instanceof StaffUser) {
            throw new ScopeContextMismatch('The staff principal cannot be restored.');
        }
        $this->assertActiveStaff($staff);

        return $this->frame->run(principal: $staff, work: $work);
    }

    private function assertActiveStaff(StaffUser $staff): void
    {
        if (! $staff->mayAct()) {
            throw new ScopeContextMismatch('The staff principal is no longer active.');
        }

        $installationId = $this->config->get('flexcms.installation_id');
        if (is_string($installationId) && $installationId !== '' && $staff->installation_id !== $installationId) {
            throw new ScopeContextMismatch('The staff principal belongs to another installation.');
        }
    }
}
