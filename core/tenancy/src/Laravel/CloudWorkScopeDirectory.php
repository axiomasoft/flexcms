<?php

declare(strict_types=1);

namespace FlexCMS\Tenancy\Laravel;

use FlexCMS\Foundation\Context\Contracts\WorkScopeDirectory;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\WorkspaceRef;
use FlexCMS\Foundation\Context\Exceptions\ScopeContextMismatch;
use FlexCMS\Tenancy\Account\Contracts\AccountRead;
use FlexCMS\Tenancy\Laravel\Support\TenancyOptions;
use FlexCMS\Tenancy\Workspace\Internal\Models\Workspace;
use Packman\Attributes\Internal;

#[Internal]
final readonly class CloudWorkScopeDirectory implements WorkScopeDirectory
{
    public function __construct(private AccountRead $accounts, private TenancyOptions $options) {}

    public function account(string $accountId): AccountRef
    {
        return $this->accounts->find(accountId: $accountId, connectionName: $this->options->centralConnection) ?? throw new ScopeContextMismatch('The account is unavailable.');
    }

    public function workspace(string $workspaceId): WorkspaceRef
    {
        $workspace = Workspace::query()->find($workspaceId) ?? throw new ScopeContextMismatch('The workspace is unavailable.');

        return new WorkspaceRef(id: $workspace->id, slug: $workspace->slug, type: $workspace->type, path: $workspace->path, parentId: $workspace->parent_id);
    }
}
