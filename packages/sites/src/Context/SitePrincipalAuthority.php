<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Context;

use Closure;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Data\{ScopePrincipal, TenantContext};
use CoreX\Context\Laravel\WorkAuthentication;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Auth\{SiteUser, SiteUserProvider};
use FlexCMS\Sites\Denied;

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
        $user = auth()->user();
        if (!$user instanceof SiteUser || $context->id() !== $user->scope->accountId || $context->workspace !== null) {
            throw new Denied('principal');
        }
        return $this->users->member($user->scope, $user->principalId(), $user->version);
    }

    public function current(TenantContext $context): ScopePrincipal
    {
        if (($guest = $this->activeGuest()) !== null) {
            return $guest->current($context);
        }
        return new ScopePrincipal('user', $this->verified($context)->principalId());
    }

    public function run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed
    {
        if (($guest = $this->activeGuest()) !== null) {
            return $guest->run($scope, $context, $durable, $work);
        }
        if ($durable !== app()->bound(\FlexCMS\Sites\Queue\SiteJobPayload::class)) {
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
