<?php

declare(strict_types=1);

namespace FlexCMS\Forms;

use Closure;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Data\ScopePrincipal;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Context\PublicAction;
use FlexCMS\Sites\Denied;
use FlexCMS\Sites\SiteScope;
use FlexCMS\Sites\Viewer;

/** Same non-durable service admission as CartAccess, restricted to the forms.submit frame. */
final readonly class GuestPrincipal implements WorkPrincipalAuthority
{
    public function __construct(private SiteScope $site, private string $sender) {}

    public function current(TenantContext $context): ScopePrincipal
    {
        if (! $context->isBoxed() || $context->workspace instanceof WorkspaceRef || $context->id() !== $this->site->accountId
            || ! app(SiteScope::class)->equals($this->site) || ! app(Viewer::class)->equals(Viewer::guest()) || ! auth()->guard()->guest()
            || ! app()->bound(PublicAction::class) || app(PublicAction::class) !== PublicAction::SubmitForm) {
            throw new Denied;
        }

        return new ScopePrincipal('service', 'forms.'.$this->sender);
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
