<?php

declare(strict_types=1);

namespace FlexStore\Storefront\Access;

use Closure;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Data\ScopePrincipal;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;
use Illuminate\Support\Facades\Auth;

/** Non-durable service identity for one guest operation, never a panel user. */
final readonly class GuestPrincipal implements WorkPrincipalAuthority
{
    public function __construct(private SiteScope $site, private string $subject) {}

    public function current(TenantContext $context): ScopePrincipal
    {
        if (! $context->isBoxed() || $context->workspace instanceof WorkspaceRef || $context->id() !== $this->site->accountId
            || ! app(SiteScope::class)->equals($this->site)
            || ! app(Viewer::class)->equals(Viewer::guest())
            || ! Auth::guest()) {
            throw new Denied;
        }

        return new ScopePrincipal('service', 'storefront.'.$this->subject);
    }

    public function run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed
    {
        $this->site->physical->assertScope($scope);
        if ($durable || $scope->principalKind !== 'service' || $scope->principalId !== $this->current($context)->id) {
            throw new Denied;
        }

        return $work();
    }
}
