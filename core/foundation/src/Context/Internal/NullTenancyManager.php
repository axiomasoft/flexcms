<?php

declare(strict_types=1);

namespace FlexCMS\Foundation\Context\Internal;

use Closure;
use FlexCMS\Foundation\Context\Contracts\TenancyManager;
use FlexCMS\Foundation\Context\Contracts\TenantContextResolver;
use FlexCMS\Foundation\Context\Data\AccountRef;
use FlexCMS\Foundation\Context\Data\TenantContext;
use FlexCMS\Foundation\Context\Data\WorkspaceRef;
use Packman\Attributes\Internal;

/**
 * Boxed-install default: a single constant account context, no tenant
 * bootstrap, `initialized()` always true. Cloud installs (`flexcms/tenancy`
 * present) rebind {@see TenancyManager} to its own database engine — same
 * pattern as the module-activation-gate boxed/cloud seam.
 *
 * @internal
 */
#[Internal]
final readonly class NullTenancyManager implements TenancyManager
{
    /** @param Closure():TenantContextResolver $resolver */
    public function __construct(
        private Closure $resolver,
    ) {}

    public function context(): TenantContext
    {
        return ($this->resolver)()->current();
    }

    public function initialized(): bool
    {
        return true;
    }

    public function initialize(AccountRef $account): void
    {
        // no-op — boxed installs run a single constant account.
    }

    public function setWorkspace(?WorkspaceRef $workspace): void
    {
        // no-op — boxed installs have no workspace tier.
    }

    public function end(): void
    {
        // no-op.
    }

    public function runFor(AccountRef $account, ?WorkspaceRef $workspace, Closure $callback): mixed
    {
        return $callback();
    }
}
