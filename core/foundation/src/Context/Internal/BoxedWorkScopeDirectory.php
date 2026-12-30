<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Internal;

use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Contracts\WorkScopeDirectory;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\WorkspaceRef;
use FlexCMS\Foundation\Context\Exceptions\ScopeContextMismatch;
use Packman\Attributes\Internal;

#[Internal]
final readonly class BoxedWorkScopeDirectory implements WorkScopeDirectory
{
    public function __construct(private TenantContextResolver $contexts) {}

    public function account(string $accountId): AccountRef
    {
        $account = $this->contexts->current()->account;

        return $account->id === $accountId ? $account : throw new ScopeContextMismatch('Unknown boxed account.');
    }

    public function workspace(string $workspaceId): WorkspaceRef
    {
        $workspace = $this->contexts->current()->workspace;

        return $workspace?->id === $workspaceId ? $workspace : throw new ScopeContextMismatch('Unknown boxed workspace.');
    }
}
