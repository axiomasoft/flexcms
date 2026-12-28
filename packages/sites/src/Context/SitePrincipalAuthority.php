<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use Closure;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Data\ScopePrincipal;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Context\Laravel\WorkAuthentication;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Auth\SiteUser;
use FlexCMS\Sites\Auth\SiteUserProvider;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\Queue\SiteJobPayload;

final readonly class SitePrincipalAuthority implements WorkPrincipalAuthority
{
    public function __construct(
        private SiteUserProvider $users,
        private WorkAuthentication $auth,
        private ?GuestWorkScope $guestScope = null,
    ) {}

    private function activeGuest(): ?WorkPrincipalAuthority
    {
        return $this->guestScope?->current();
    }

    private function verified(TenantContext $context): SiteUser
    {
        $user = SiteUser::fromGuard();
        if (! $user instanceof SiteUser || $context->id() !== $user->scope->accountId || $context->workspace instanceof WorkspaceRef) {
            throw new Denied('principal');
        }

        return $this->users->member($user->scope, $user->principalId(), $user->version);
    }

    public function current(TenantContext $context): ScopePrincipal
    {
        if (($guest = $this->activeGuest()) instanceof WorkPrincipalAuthority) {
            return $guest->current($context);
        }

        return new ScopePrincipal('user', $this->verified($context)->principalId());
    }

    public function run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed
    {
        if (($guest = $this->activeGuest()) instanceof WorkPrincipalAuthority) {
            return $guest->run($scope, $context, $durable, $work);
        }
        if ($durable !== app()->bound(SiteJobPayload::class)) {
            throw new Denied('job');
        }
        $user = $this->verified($context);
        $user->scope->physical->assertScope($scope);
        if ($scope->principalKind !== 'user' || $scope->principalId !== $user->principalId()) {
            throw new Denied('principal');
        }

        return $this->auth->run($user, $work);
    }
}
