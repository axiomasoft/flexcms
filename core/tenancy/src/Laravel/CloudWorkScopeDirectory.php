<?php

declare(strict_types=1);

namespace Flex\Tenancy\Laravel;

use Flex\Foundation\Context\Contracts\WorkScopeDirectory;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Flex\Tenancy\Account\Contracts\AccountRead;
use Flex\Tenancy\Laravel\Support\TenancyOptions;
use Flex\Tenancy\Workspace\Internal\Models\Workspace;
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
