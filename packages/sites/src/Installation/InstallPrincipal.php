<?php

declare(strict_types=1);

namespace FlexCMS\Sites\Installation;

use Closure;
use CoreX\Context\Contracts\WorkPrincipalAuthority;
use CoreX\Context\Data\ScopePrincipal;
use CoreX\Context\Data\TenantContext;
use CoreX\Context\Data\WorkspaceRef;
use CoreX\Data\Data\DataScope;
use FlexCMS\Sites\Denied;

/** Only for creating the site and membership before any user can authenticate. */
final readonly class InstallPrincipal implements WorkPrincipalAuthority
{
    public function __construct(private VerifiedInstall $install) {}

    public function current(TenantContext $context): ScopePrincipal
    {
        if ($this->install->account() !== $context->id() || ! $context->isBoxed() || $context->workspace instanceof WorkspaceRef) {
            throw new Denied('installer');
        }

        return new ScopePrincipal('service', $this->install->subjectId);
    }

    public function run(DataScope $scope, TenantContext $context, bool $durable, Closure $work): mixed
    {
        $principal = $this->current($context);
        if ($durable || $principal->kind !== $scope->principalKind || $principal->id !== $scope->principalId) {
            throw new Denied('installer');
        }

        return $work();
    }
}
