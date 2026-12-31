<?php

declare(strict_types=1);

namespace Flex\Site\Scopes;

use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Contracts\WorkScopeDirectory;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\Exceptions\CentralContextException;
use Flex\Foundation\Context\Exceptions\ScopeContextMismatch;
use Illuminate\Database\DatabaseManager;

/**
 * Boxed-mode {@see WorkScopeDirectory} backed by `site_sites`.
 * Fails closed for unknown, inactive, or cross-account sites.
 */
final readonly class SiteWorkScopeDirectory implements WorkScopeDirectory
{
    public function __construct(
        private TenantContextResolver $contexts,
        private DatabaseManager $databases,
    ) {}

    public function account(string $accountId): AccountRef
    {
        try {
            $account = $this->contexts->current()->account;
            if ($account->id === $accountId) {
                return $account;
            }
        } catch (CentralContextException) {
            // Fall through to site_sites lookup for unbound durable jobs.
        }

        $exists = $this->databases->connection()
            ->table('site_sites')
            ->where('account_id', $accountId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw new ScopeContextMismatch('Unknown boxed account.');
        }

        return new AccountRef(
            id: $accountId,
            slug: 'boxed',
            status: 'active',
            features: [],
            limits: [],
        );
    }

    public function workspace(string $workspaceId): WorkspaceRef
    {
        $current = $this->contexts->current();
        if ($current->workspace?->id === $workspaceId) {
            return $current->workspace;
        }

        $row = $this->databases->connection()
            ->table('site_sites')
            ->where('site_id', $workspaceId)
            ->where('account_id', $current->account->id)
            ->where('is_active', true)
            ->first(['site_id', 'handle']);

        if ($row !== null && is_string($row->site_id ?? null) && is_string($row->handle ?? null)) {
            return new WorkspaceRef(
                id: $row->site_id,
                slug: $row->handle,
                type: 'site',
                path: '/'.$row->handle,
                parentId: null,
            );
        }

        throw new ScopeContextMismatch('Unknown boxed workspace.');
    }
}
