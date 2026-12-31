<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Data;

use Packman\Attributes\Api;
use Packman\Context\Contracts\ContextScopeInterface;

/**
 * The current account/workspace pair a request or job runs under. Resolved
 * from the active ExecutionContext (or flexcms/tenancy when enabled).
 */
#[Api(since: '1.0')]
final readonly class TenantContext implements ContextScopeInterface
{
    public function __construct(
        public AccountRef $account,
        public ?WorkspaceRef $workspace = null,
        private bool $boxed = false,
    ) {}

    /**
     * True iff this context runs in single-tenant boxed isolation mode.
     */
    public function id(): string
    {
        return $this->account->id;
    }

    public function isBoxed(): bool
    {
        return $this->boxed;
    }

    public function forWorkspace(WorkspaceRef $workspace): self
    {
        return new self(account: $this->account, workspace: $workspace, boxed: $this->boxed);
    }
}
