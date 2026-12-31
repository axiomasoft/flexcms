<?php

declare(strict_types=1);

namespace Flex\Foundation\Context\Internal;

use Closure;
use Flex\Foundation\Context\ConfiguredInstallation;
use Flex\Foundation\Context\ContextStateHolder;
use Flex\Foundation\Context\Contracts\TenancyManager;
use Flex\Foundation\Context\Contracts\TenantContextResolver;
use Flex\Foundation\Context\Data\AccountRef;
use Flex\Foundation\Context\Data\TenantContext;
use Flex\Foundation\Context\Data\WorkspaceRef;
use Flex\Foundation\Context\Exceptions\CentralContextException;
use Flex\Foundation\Context\ExecutionContext;
use Flex\Foundation\Context\ScopeDimension;
use Packman\Attributes\Internal;
use Tenant\Enums\IsolationMode;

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
    /**
     * @param  Closure():TenantContextResolver  $resolver
     * @param  (Closure():ContextStateHolder)|null  $holder
     * @param  (Closure():ConfiguredInstallation)|null  $installation
     */
    public function __construct(
        private Closure $resolver,
        private ?Closure $holder = null,
        private ?Closure $installation = null,
    ) {}

    public function context(): ?TenantContext
    {
        try {
            return ($this->resolver)()->current();
        } catch (CentralContextException) {
            return null;
        }
    }

    public function initialized(): bool
    {
        return $this->context() !== null;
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
        if (! $this->holder instanceof Closure) {
            return $callback();
        }

        $holder = ($this->holder)();
        $previous = $holder->current();
        $configured = $this->installation instanceof Closure ? ($this->installation)() : null;
        $installationId = $previous instanceof ExecutionContext
            ? $previous->installationId
            : ($configured !== null && $configured->installationId !== '' ? $configured->installationId : $account->id);

        $ctx = new ExecutionContext(
            installationId: $installationId,
            tenantId: $account->id,
            isolationMode: IsolationMode::Single,
            scope: $workspace instanceof WorkspaceRef
                ? new ScopeDimension($account->id, $workspace->type, $workspace->id)
                : new ScopeDimension($account->id, 'account', $account->id),
            locale: $previous instanceof ExecutionContext ? $previous->locale : 'ru',
            channel: $previous instanceof ExecutionContext ? $previous->channel : 'cli',
            restoreEpoch: $previous instanceof ExecutionContext
                ? $previous->restoreEpoch
                : ($configured->restoreEpoch ?? ConfiguredInstallation::INITIAL_EPOCH),
            appId: $previous instanceof ExecutionContext
                ? $previous->appId
                : ($configured->appId ?? ExecutionContext::defaultAppIdForInstallation($installationId)),
        );

        $holder->bind($ctx);
        try {
            return $callback();
        } finally {
            $holder->restore($previous);
        }
    }
}
