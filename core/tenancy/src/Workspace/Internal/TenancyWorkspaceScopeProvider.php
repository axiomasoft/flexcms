<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Workspace\Internal;

use FlexCMS\Foundation\Context\Laravel\WorkspaceScopeProvider;
use FlexCMS\Tenancy\Laravel\Scopes\WorkspaceScope;
use Override;
use Packman\Attributes\Internal;

/** @internal tenancy's answer to the kernel's workspace-isolation contract. */
#[Internal]
final readonly class TenancyWorkspaceScopeProvider implements WorkspaceScopeProvider
{
    #[Override]
    public function scopeClass(): string
    {
        return WorkspaceScope::class;
    }
}
